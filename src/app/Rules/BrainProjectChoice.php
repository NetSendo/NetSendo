<?php

namespace App\Rules;

use App\Services\Brain\Projects\ProjectDirectory;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;

/** 'auto', 'none' or the id of an active project of the signed-in user. */
final class BrainProjectChoice implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === 'auto' || $value === 'none') {
            return;
        }

        // An API key signs its user in on the request only, not on a guard
        $user = request()->user() ?? Auth::user();

        if (! $user || ! app(ProjectDirectory::class)->find($user->id, $value)) {
            $fail('validation.in')->translate();
        }
    }
}
