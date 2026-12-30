<?php

namespace App\Console\Commands;

use App\Models\BrainProject;
use App\Services\Brain\Projects\SaleProject;
use Illuminate\Console\Command;

class RecalculateSaleProjectsCommand extends Command
{
    protected $signature = 'brain:recalculate-sale-projects {--user= : only this user}';

    protected $description = 'Work out again which Brain project each sale of the ledger belongs to';

    public function handle(SaleProject $sales): int
    {
        $user = $this->option('user');

        if ($user !== null && ! ctype_digit((string) $user)) {
            $this->error('--user takes a user id.');

            return self::FAILURE;
        }

        $users = $user !== null
            ? collect([(int) $user])
            : BrainProject::query()->distinct()->orderBy('user_id')->pluck('user_id');

        foreach ($users as $id) {
            $this->info("User {$id}: {$sales->recalculate((int) $id)} sales changed.");
        }

        return self::SUCCESS;
    }
}
