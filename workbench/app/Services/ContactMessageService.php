<?php

namespace Workbench\App\Services;

use Workbench\App\Models\ContactMessage;

class ContactMessageService
{
    public function create(array $data): ContactMessage
    {
        return ContactMessage::create($data);
    }
}
