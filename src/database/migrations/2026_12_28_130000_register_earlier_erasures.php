<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Enters into the register the people erased before it existed: every address the blocklist
 * of an account holds for a GDPR erasure. It only adds entries. The clean-up of what such an
 * erasure left behind is done later, by `gdpr:resume-sweeps`.
 */
return new class extends Migration
{
    private const PORTION = 500;

    public function up(): void
    {
        $owners = DB::table('suppression_list')
            ->join('users', 'users.id', '=', 'suppression_list.user_id')
            ->where('suppression_list.reason', 'gdpr_erasure')
            ->selectRaw('DISTINCT COALESCE(users.admin_user_id, users.id) AS owner_id')
            ->pluck('owner_id');

        foreach ($owners as $ownerId) {
            $userIds = DB::table('users')->where('id', $ownerId)->orWhere('admin_user_id', $ownerId)->pluck('id')->all();

            foreach (array_chunk($this->blocked($userIds), self::PORTION, true) as $portion) {
                $this->register((int) $ownerId, $userIds, $portion);
            }
        }
    }

    /** Nothing: by now the owner may have acted on an entry, and it is the proof of what was done. */
    public function down(): void {}

    /**
     * @param  array<int, int>  $userIds
     * @return array<string, string> normalised address => when it was first blocked
     */
    private function blocked(array $userIds): array
    {
        $rows = DB::table('suppression_list')
            ->whereIn('user_id', $userIds)
            ->where('reason', 'gdpr_erasure')
            ->select(['email', 'suppressed_at'])
            ->cursor();
        $blocked = [];

        foreach ($rows as $row) {
            $email = $this->normalise($row->email);

            if ($email !== '' && (! isset($blocked[$email]) || $row->suppressed_at < $blocked[$email])) {
                $blocked[$email] = $row->suppressed_at;
            }
        }

        return $blocked;
    }

    /**
     * @param  array<int, int>  $userIds
     * @param  array<string, string>  $portion  address => when it was first blocked
     */
    private function register(int $ownerId, array $userIds, array $portion): void
    {
        $emails = array_keys($portion);
        // MySQL ignores accents, so what it finds is compared again here
        $found = fn (string $table, array $users) => DB::table($table)
            ->whereIn('user_id', $users)
            ->whereIn('email', $emails)
            ->pluck('email')
            ->map(fn (string $email) => $this->normalise($email))
            ->flip();
        $registered = $found('erasure_requests', [$ownerId]);
        // Those in the trash too. One stored in another spelling is found by the clean-up
        $subscribed = $found('subscribers', $userIds);
        $now = now();
        $entries = [];

        foreach ($portion as $email => $blockedAt) {
            if ($registered->has($email)) {
                continue;
            }

            $stillHere = $subscribed->has($email);

            $entries[] = [
                'user_id' => $ownerId,
                'email' => $email,
                'source' => 'earlier',
                'status' => $stillHere ? 'open' : 'completed',
                'requested_at' => $stillHere ? $now : $blockedAt,
                'completed_at' => $stillHere ? null : $blockedAt,
                'cutoff_at' => $blockedAt,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('erasure_requests')->insert($entries);
    }

    /** As SubscriberErasureService::normaliseAddress() does it */
    private function normalise(string $email): string
    {
        return mb_strtolower(trim($email, ' '));
    }
};
