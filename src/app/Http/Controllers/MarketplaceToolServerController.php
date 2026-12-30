<?php

namespace App\Http\Controllers;

use App\Services\Brain\Tools\KnownServices;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Marketplace page of a service the panel connects with one button. The page is told what
 * the account owner has of the service, so that it offers to connect, to finish the sign-in or
 * to open the tools; anyone else, and everyone while tool connections are off, is told nothing.
 */
class MarketplaceToolServerController extends Controller
{
    private const PAGES = [
        'aderlo-cloud' => 'Marketplace/AderloCloud',
        'telofia' => 'Marketplace/Telofia',
        'voxiora' => 'Marketplace/Voxiora',
        'gapli' => 'Marketplace/Gapli',
        'aiagenthub-social' => 'Marketplace/AiAgentHubSocial',
        'higgsfield' => 'Marketplace/Higgsfield',
    ];

    public function __invoke(Request $request, KnownServices $services, string $service): Response
    {
        abort_unless(isset(self::PAGES[$service]) && $services->find($service) !== null, 404);

        $manages = (bool) config('netsendo.brain_tools.enabled') && (bool) $request->user()?->isAdmin();

        return Inertia::render(self::PAGES[$service], [
            'service' => $services->state(
                $service,
                $manages ? $services->connectionOf($request->user()->id, $service) : null,
            ),
        ]);
    }
}
