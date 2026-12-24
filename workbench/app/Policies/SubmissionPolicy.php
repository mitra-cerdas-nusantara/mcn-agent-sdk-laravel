<?php

namespace Workbench\App\Policies;

use Illuminate\Contracts\Auth\Authenticatable;
use Workbench\App\Models\Submission;

class SubmissionPolicy
{
    public function submit(Authenticatable $user, Submission $submission): bool
    {
        return (string) $submission->user_id === (string) $user->getAuthIdentifier();
    }

    public function view(Authenticatable $user, Submission $submission): bool
    {
        $role = $user->role ?? 'staff';
        if ($role === 'admin') {
            return true;
        }

        return (string) $submission->user_id === (string) $user->getAuthIdentifier();
    }
}
