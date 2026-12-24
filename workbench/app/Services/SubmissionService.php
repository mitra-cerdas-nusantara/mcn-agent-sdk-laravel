<?php

namespace Workbench\App\Services;

use Illuminate\Validation\ValidationException;
use Workbench\App\Models\Submission;

class SubmissionService
{
    public function submit(Submission $submission): Submission
    {
        if ($submission->status !== 'draft') {
            throw ValidationException::withMessages(['status' => 'Hanya draf yang bisa diajukan.']);
        }

        if (empty($submission->payment_proof)) {
            throw ValidationException::withMessages(['payment_proof' => 'Unggah bukti pembayaran sebelum mengajukan.']);
        }

        $submission->update(['status' => 'submitted']);

        return $submission;
    }
}
