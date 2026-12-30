<?php

namespace App\Services\Brain\Projects;

use App\Models\BrainProject;
use App\Models\ContactList;
use App\Models\Mailbox;
use App\Models\PolarProduct;
use App\Models\StripeProduct;
use App\Models\TpayProduct;
use App\Services\Brain\Operator\ToolboxBuilder;
use Illuminate\Support\Collection;

/** The lines that tell a tool task what of its project it can use now, by name. */
final class ProjectInventory
{
    /** A longer line would cost every turn of the task and tell the model little more. */
    private const MAX_NAMES = 30;

    public function __construct(private readonly ProjectResources $resources) {}

    /** @return list<string> a kind the project has nothing usable of has no line */
    public function lines(BrainProject $project): array
    {
        $ids = $this->resources->assigned($project);
        // Only what still exists and is the owner's, whatever the stored ids point at. A switched-off
        // mailbox cannot send, and the tools of a server outside the toolbox are not there to call
        $of = fn (string $model, string $type) => $model::query()->where('user_id', $project->user_id)->whereIn('id', $ids[$type]);

        $offer = collect(['stripe_product' => StripeProduct::class, 'polar_product' => PolarProduct::class, 'tpay_product' => TpayProduct::class])
            // A retired product is not on offer, as in the list_offers tool
            ->flatMap(fn (string $model, string $type) => $of($model, $type)->active()->pluck('name'))
            ->sort()
            ->values();

        return array_values(array_filter([
            $this->line('Mailboxes of this project', $of(Mailbox::class, 'mailbox')->active()->orderBy('from_email')->orderBy('id')->pluck('from_email')),
            $this->line('Contact lists of this project', $of(ContactList::class, 'list')->orderBy('name')->orderBy('id')->pluck('name')),
            $this->line('Offer of this project', $offer),
            $this->line('Tool servers of this project', ToolboxBuilder::connections($project->user_id)
                ->whereIn('id', $ids['connection'])
                ->sortBy([['name', 'asc'], ['id', 'asc']])
                ->pluck('name')),
        ]));
    }

    private function line(string $title, Collection $names): ?string
    {
        if ($names->isEmpty()) {
            return null;
        }

        $more = $names->count() - self::MAX_NAMES;

        return "{$title}: ".$names->take(self::MAX_NAMES)->implode(', ').($more > 0 ? " (+ {$more} more)" : '');
    }
}
