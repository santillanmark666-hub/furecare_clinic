<?php

namespace App\Policies;

use App\Auth\Permissions;
use App\Enums\Role;
use App\Models\Attachment;
use App\Models\User;
use App\Support\CurrentClinic;

/** Uploaded files. Front desk access follows the clinic setting (default on). */
class AttachmentPolicy
{
    public function __construct(private readonly CurrentClinic $clinic) {}

    public function viewAny(User $user): bool
    {
        return Permissions::allows($user->role, 'attachments.view') && $this->frontDeskAllowed($user);
    }

    public function view(User $user, Attachment $attachment): bool
    {
        return Permissions::allows($user->role, 'attachments.view') && $this->frontDeskAllowed($user);
    }

    public function create(User $user): bool
    {
        return Permissions::allows($user->role, 'attachments.upload') && $this->frontDeskAllowed($user);
    }

    public function archive(User $user, Attachment $attachment): bool
    {
        return Permissions::allows($user->role, 'attachments.archive');
    }

    private function frontDeskAllowed(User $user): bool
    {
        if ($user->role !== Role::FRONT_DESK) {
            return true;
        }

        return (bool) ($this->clinic->settingsOrNull()->front_desk_can_view_attachments ?? true);
    }
}
