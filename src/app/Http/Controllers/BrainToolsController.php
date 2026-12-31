<?php

namespace App\Http\Controllers;

use App\Licensing\Feature;
use App\Models\BrainConnection;
use App\Services\Brain\Tools\ConnectionAuthorizer;
use App\Services\Brain\Tools\ConnectionClient;
use App\Services\Brain\Tools\ConnectionPresenter;
use App\Services\Brain\Tools\Data\ProbeResult;
use App\Services\Brain\Tools\Enums\ConnectionAuth;
use App\Services\Brain\Tools\Enums\ConnectionStatus;
use App\Services\Brain\Tools\Enums\ToolLevel;
use App\Services\Brain\Tools\Exceptions\ConnectionUnavailable;
use App\Services\Brain\Tools\Exceptions\LoginFailed;
use App\Services\Brain\Tools\Exceptions\LoginRequired;
use App\Services\Brain\Tools\Exceptions\ServerRefused;
use App\Services\Brain\Tools\Exceptions\ServerUnreachable;
use App\Services\Brain\Tools\Exceptions\ToolNotPermitted;
use App\Services\Brain\Tools\KnownServices;
use App\Services\Brain\Tools\ServerProbe;
use App\Services\Brain\Tools\ToolCatalogue;
use App\Services\LicenseService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * The account owner's connections to outside tool servers (GOLD). The page, reading a tool list,
 * pausing and disconnecting are open on SILVER; `brain.tools` and `licensed:brain_external_tools` on the
 * routes decide who gets in.
 */
class BrainToolsController extends Controller
{
    public function __construct(
        private readonly ConnectionAuthorizer $authorizer,
        private readonly ConnectionClient $client,
        private readonly ToolCatalogue $catalogue,
        private readonly ConnectionPresenter $presenter,
        private readonly KnownServices $services,
    ) {}

    /** GET /brain/tools */
    public function index(Request $request, LicenseService $license): Response
    {
        $userId = $request->user()->id;

        return Inertia::render('Brain/Tools/Index', [
            'connections' => $this->presenter->connections($userId),
            'services' => $this->services->states($userId),
            'limits' => [
                'max_enabled_tools' => (int) config('netsendo.brain_tools.max_enabled_tools'),
                'enabled_now' => $this->catalogue->enabledCount($userId),
            ],
            'callback_url' => $this->callbackUrl(),
            'licensed' => $license->allows(Feature::BrainExternalTools),
        ]);
    }

    /** POST /brain/tools/probe */
    public function probe(Request $request, ServerProbe $probe): JsonResponse
    {
        $url = $request->validate(['url' => 'required|string|max:500'])['url'];

        return $this->answering(function () use ($probe, $url): JsonResponse {
            $found = $probe->probe($url);

            return response()->json([
                'auth' => $found->auth,
                'server_name' => $found->serverName,
                'host' => (new BrainConnection(['url' => $url]))->host(),
                'scopes' => $found->scopes,
                'can_register' => $found->canRegister,
            ]);
        });
    }

    /** POST /brain/tools/connections */
    public function store(Request $request, ServerProbe $probe): JsonResponse
    {
        $input = $request->validate([
            'url' => 'required|string|max:500',
            'name' => 'nullable|string|max:120',
            ...$this->loginRules(),
        ]);

        return $this->answering(
            fn (): JsonResponse => $this->add($request, $probe->probe($input['url']), $input),
            loginRequired: 'errors.token_rejected',
        );
    }

    /**
     * POST /brain/tools/services/{service}/connect: one button for a service the panel knows.
     * Nothing of the request is read but the key: the address and the name are ours.
     */
    public function connectService(Request $request, ServerProbe $probe, string $service): JsonResponse
    {
        $known = $this->services->find($service) ?? abort(404);
        $connection = $this->services->connectionOf($request->user()->id, $service);

        if ($connection !== null && ! $this->awaitsLogin($connection)) {
            return response()->json(['connection' => $this->presenter->connection($connection)]);
        }

        if ($connection !== null) {
            return $this->signInAgain($request, $probe, $connection, [], $known);
        }

        return $this->answering(service: $known, action: function () use ($request, $probe, $known): JsonResponse {
            $found = $probe->probe($known['url']);

            // The services sign in on their own page; one that hides it now is not asked for a token.
            if ($found->auth === ConnectionAuth::Token->value) {
                return $this->refusal(__('brain.tools.errors.service_sign_in', ['name' => $known['name']]));
            }

            return $this->add($request, $found, ['name' => $known['name']]);
        });
    }

    /** GET /brain/tools/oauth/callback: the return from the server's login page */
    public function callback(Request $request): RedirectResponse
    {
        $back = redirect()->route('brain.tools.index');

        try {
            // Also with an `error` in the address: finish() refuses it and forgets the login.
            $connection = $this->authorizer->finish($request->user());
        } catch (LoginFailed $e) {
            return $back->with('error', $this->explain($e));
        }

        $warning = $this->readTools($connection);

        if ($warning !== null) {
            return $back->with('error', $warning);
        }

        // Straight to the tools of the new connection: giving them levels is what comes next.
        return redirect()->route('brain.tools.index', ['review' => $connection->id])
            ->with('success', __('brain.tools.messages.connected'));
    }

    /** POST /brain/tools/connections/{connection}/reconnect */
    public function reconnect(Request $request, ServerProbe $probe, string $connection): JsonResponse
    {
        $connection = $this->connection($request, $connection);

        if (! $this->awaitsLogin($connection)) {
            return $this->refusal(__('brain.tools.errors.not_reconnectable'));
        }

        return $this->signInAgain($request, $probe, $connection, $request->validate($this->loginRules()));
    }

    /**
     * A new sign-in for a connection that waits for one; its name, tools and levels stay.
     *
     * @param  array{key: string, name: string, url: string}|null  $service  when its one button asked
     */
    private function signInAgain(Request $request, ServerProbe $probe, BrainConnection $connection, array $input, ?array $service = null): JsonResponse
    {
        return $this->answering(service: $service, action: function () use ($probe, $connection, $input): JsonResponse {
            $found = $probe->probe($connection->url);

            // A server that now wants a token is the exception: the page asks the owner for it.
            if ($found->auth !== $connection->auth->value && $found->auth !== ConnectionAuth::Token->value) {
                return $this->refusal(__('brain.tools.errors.sign_in_changed'));
            }

            // Nothing is saved here: the authorizer stores it only when the sign-in gets somewhere.
            if (array_key_exists('scopes', $input) || $found->auth !== ConnectionAuth::OAuth->value) {
                $connection->scopes = $scopes = $this->announced($input['scopes'] ?? [], $found);
            } else {
                // Asked for is what the server still announces; what the owner ticked stays stored.
                $ticked = $connection->scopes ?? [];
                $scopes = array_values(array_intersect($ticked, $found->scopes));

                // Asking for none would leave it to the server how much access it gives.
                if ($ticked !== [] && $scopes === []) {
                    return $this->refusal(__('brain.tools.errors.permissions_gone'));
                }
            }

            $connection->fill($this->signInData($found, $input));

            return $this->signedIn(
                $connection,
                $this->signIn($connection, $input['token'] ?? null, $this->asking($connection, $found, $scopes)),
            );
        }, loginRequired: 'errors.token_rejected');
    }

    /** POST /brain/tools/connections/{connection}/refresh */
    public function refresh(Request $request, string $connection): JsonResponse
    {
        $connection = $this->connection($request, $connection);

        return $this->answering(function () use ($connection): JsonResponse {
            $report = $this->client->syncTools($connection);

            return response()->json([
                'connection' => $this->presenter->connection($connection),
                'report' => [
                    'added' => $report->added,
                    'changed' => $report->changed,
                    'missing' => $report->missing,
                    'switched_off' => $report->switchedOff,
                    'skipped' => $report->skipped,
                ],
            ]);
        });
    }

    /** GET /brain/tools/connections/{connection}/tools */
    public function tools(Request $request, string $connection): JsonResponse
    {
        return response()->json(['tools' => $this->presenter->tools($this->connection($request, $connection))]);
    }

    /** PUT /brain/tools/connections/{connection}/tools */
    public function updateTools(Request $request, string $connection): JsonResponse
    {
        $this->connection($request, $connection);
        $request->validate(['tools' => 'present|array', 'tools.*' => 'array']);

        $saved = DB::transaction(function () use ($request, $connection): BrainConnection {
            // Locked, so that a disconnect cannot end between the check and the save.
            $locked = $this->connection($request, $connection, lock: true);
            // Not the validated copy: validation may reorder the rows.
            $this->catalogue->saveReview($locked, $request->input('tools'));

            return $locked;
        });

        return response()->json(['connection' => $this->presenter->connection($saved)]);
    }

    /** POST /brain/tools/connections/{connection}/tools/{tool}/try */
    public function try(Request $request, string $connection, string $tool): JsonResponse
    {
        $connection = $this->connection($request, $connection);
        $tool = $connection->tools()->findOrFail($tool);

        if ($tool->level !== ToolLevel::Read) {
            return $this->refusal(__('brain.tools.errors.tool_not_read'));
        }

        $arguments = $this->arguments($request);

        if ($arguments === null) {
            return $this->refusal(__('brain.tools.errors.arguments_not_object'));
        }

        return $this->answering(function () use ($connection, $tool, $arguments): JsonResponse {
            $result = $this->client->call($connection, $tool, $arguments, 'manual_try');

            return response()->json([
                'text' => $result->text,
                'truncated' => $result->truncated,
                'is_error' => $result->isError,
            ]);
        });
    }

    /** PUT /brain/tools/connections/{connection}/pause: Brain leaves its tools alone, the login stays */
    public function pause(Request $request, string $connection): JsonResponse
    {
        $connection = $this->connection($request, $connection);
        $request->validate(['paused' => 'required|boolean']);

        if ($request->boolean('paused') !== $connection->isPaused()) {
            $connection->update(['paused_at' => $connection->isPaused() ? null : now()]);
        }

        return response()->json(['connection' => $this->presenter->connection($connection)]);
    }

    /** DELETE /brain/tools/connections/{connection} */
    public function destroy(Request $request, string $connection): JsonResponse
    {
        $this->authorizer->disconnect($this->connection($request, $connection));

        return response()->json(['ok' => true]);
    }

    /** The owner's connection. Another account's, a disconnected and a missing one look the same. */
    private function connection(Request $request, string $id, bool $lock = false): BrainConnection
    {
        return BrainConnection::forOwner($request->user()->id)
            ->where('status', '!=', ConnectionStatus::Disconnected)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->findOrFail($id);
    }

    private function awaitsLogin(BrainConnection $connection): bool
    {
        return in_array($connection->status, [ConnectionStatus::Pending, ConnectionStatus::NeedsReauth], true);
    }

    /**
     * Stores a new connection and signs in to it; a sign-in that cannot start leaves no row.
     *
     * @param  array<string, mixed>  $input  what the owner gave: name, scopes, token, client data
     */
    private function add(Request $request, ProbeResult $found, array $input): JsonResponse
    {
        $scopes = $this->announced($input['scopes'] ?? [], $found);

        $connection = new BrainConnection([
            'user_id' => $request->user()->id,
            'url' => $found->url,
            'scopes' => $scopes,
        ]);
        $connection->fill($this->signInData($found, $input));
        $name = $input['name'] ?? (trim((string) $found->serverName) ?: $connection->host());
        $connection->fill(['name' => mb_substr($name, 0, 120)])->save();

        try {
            $loginAddress = $this->signIn($connection, $input['token'] ?? null, $this->asking($connection, $found, $scopes));
        } catch (Throwable $e) {
            // Only a login that has started, or one that worked, leaves a row behind.
            $connection->delete();

            throw $e;
        }

        return $this->signedIn($connection, $loginAddress);
    }

    /**
     * What a sign-in asks the server for. With nothing ticked that is left to the server, but a
     * service the panel knows is asked for all it announces: its own page is where the owner
     * chooses, and it can only offer there what it was asked for.
     *
     * @param  list<string>  $ticked
     * @return list<string>
     */
    private function asking(BrainConnection $connection, ProbeResult $found, array $ticked): array
    {
        return $ticked === [] && $this->services->keyOf($connection) !== null ? $found->scopes : $ticked;
    }

    private function loginRules(): array
    {
        return [
            'scopes' => 'nullable|array',
            'scopes.*' => 'string',
            'token' => 'nullable|string',
            'client_id' => 'nullable|string|max:255|required_with:client_secret',
            'client_secret' => 'nullable|string|max:4096',
        ];
    }

    /**
     * The ticked scopes, all of which the server must announce.
     *
     * @return list<string>
     */
    private function announced(array $scopes, ProbeResult $found): array
    {
        if (array_diff($scopes, $found->scopes) !== []) {
            throw ValidationException::withMessages(['scopes' => __('brain.tools.errors.unknown_scope')]);
        }

        return array_values(array_unique($scopes));
    }

    /** How to sign in is what the server said; the browser only brings a client of its own. */
    private function signInData(ProbeResult $found, array $input): array
    {
        $data = ['auth' => $found->auth, 'auth_server' => $found->authServer ?: null];

        if ($found->auth === ConnectionAuth::OAuth->value && isset($input['client_id'])) {
            $data += [
                'oauth_client_id' => $input['client_id'],
                'oauth_client_secret' => $input['client_secret'] ?? null,
                'oauth_client_source' => 'manual',
            ];
        }

        return $data;
    }

    /**
     * Starts the login and returns its address, or connects at once and returns null.
     *
     * @param  ?list<string>  $scopes  what to ask for, when that is less than the connection's scopes
     */
    private function signIn(BrainConnection $connection, #[\SensitiveParameter] ?string $token, ?array $scopes = null): ?string
    {
        if ($connection->auth === ConnectionAuth::OAuth) {
            return $this->authorizer->start($connection, $this->callbackUrl(), $scopes);
        }

        $this->authorizer->connectWithToken($connection, $token);

        return null;
    }

    private function signedIn(BrainConnection $connection, ?string $loginAddress): JsonResponse
    {
        if ($loginAddress !== null) {
            return response()->json(['authorize_url' => $loginAddress]);
        }

        $warning = $this->readTools($connection);

        return response()->json([
            'connection' => $this->presenter->connection($connection),
            'warning' => $warning,
        ]);
    }

    /**
     * The first tool list of a new login. Null, or why the owner should not expect tools yet:
     * the login stays, whatever went wrong with the list.
     */
    private function readTools(BrainConnection $connection): ?string
    {
        try {
            $this->client->syncTools($connection);

            return null;
        } catch (LoginRequired) {
            // The connection now needs a new login: refreshing it would be refused.
            return __('brain.tools.warnings.login_refused');
        } catch (ConnectionUnavailable|ServerRefused|ServerUnreachable) {
            // Expected, and recorded on the connection.
        } catch (Throwable $e) {
            report($e);
        }

        return __('brain.tools.warnings.tool_list_unread');
    }

    private function callbackUrl(): string
    {
        return route('brain.tools.callback');
    }

    /**
     * @param  Closure(): JsonResponse  $action
     * @param  string  $loginRequired  the text for a server that wants a (new) login
     * @param  array{key: string, name: string, url: string}|null  $service  the service whose one button asked
     */
    private function answering(Closure $action, string $loginRequired = 'errors.login_required', ?array $service = null): JsonResponse
    {
        try {
            return $action();
        } catch (LoginRequired) {
            return $this->refusal(__("brain.tools.{$loginRequired}"));
        } catch (LoginFailed $e) {
            // The page asks for what is missing: client data of one's own, or a token.
            return $this->refusal($this->explain($e, $service), ['reason' => $e->reason]);
        } catch (ConnectionUnavailable|ServerRefused|ServerUnreachable|ToolNotPermitted $e) {
            return $this->refusal($this->explain($e, $service));
        }
    }

    /**
     * Our own text for a failure: the exception's may repeat what a server answered. The owner
     * of a service with one button typed no address and has no form for client data, so what
     * the other texts tell to check or fill in is said for the service instead.
     */
    private function explain(ConnectionUnavailable|LoginFailed|ServerRefused|ServerUnreachable|ToolNotPermitted $e, ?array $service = null): string
    {
        $ofService = $service === null ? null : match (true) {
            // ServerRefused is always about the address, which is ours here
            $e instanceof ServerUnreachable, $e instanceof ServerRefused => 'service_unavailable',
            $e instanceof LoginFailed && $e->reason === 'manual_registration_required' => 'service_registration',
            default => null,
        };

        if ($ofService !== null) {
            return __("brain.tools.errors.{$ofService}", ['name' => $service['name']]);
        }

        return __('brain.tools.'.match (true) {
            $e instanceof LoginFailed => "login_failed.{$e->reason}",
            $e instanceof ServerRefused => "errors.{$e->reason}",
            $e instanceof ServerUnreachable => 'errors.unreachable',
            $e instanceof ToolNotPermitted => 'errors.tool_not_permitted',
            default => 'errors.unavailable',
        });
    }

    private function refusal(string $message, array $more = []): JsonResponse
    {
        return response()->json(['message' => $message, ...$more], 422);
    }

    /**
     * The arguments as typed, read from the body itself: the request's input is trimmed and its
     * empty strings are nulls, and an empty object inside would turn into a list.
     *
     * @return ?array<string, mixed> null when the body does not give a JSON object
     */
    private function arguments(Request $request): ?array
    {
        $content = trim((string) $request->getContent());

        if ($content === '') {
            return [];
        }

        $body = json_decode($content);

        // Also what is not JSON at all.
        if (! is_object($body)) {
            return null;
        }

        if (! property_exists($body, 'arguments')) {
            return [];
        }

        return is_object($body->arguments) ? (array) $body->arguments : null;
    }
}
