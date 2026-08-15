<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Cai;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class CaiPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:Cai');
    }

    public function view(AuthUser $authUser, Cai $cai): bool
    {
        return $authUser->can('View:Cai');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:Cai');
    }

    public function update(AuthUser $authUser, Cai $cai): bool
    {
        return $authUser->can('Update:Cai');
    }

    public function delete(AuthUser $authUser, Cai $cai): bool
    {
        return $authUser->can('Delete:Cai');
    }

    public function restore(AuthUser $authUser, Cai $cai): bool
    {
        return $authUser->can('Restore:Cai');
    }

    public function forceDelete(AuthUser $authUser, Cai $cai): bool
    {
        return $authUser->can('ForceDelete:Cai');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:Cai');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:Cai');
    }

    public function replicate(AuthUser $authUser, Cai $cai): bool
    {
        return $authUser->can('Replicate:Cai');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:Cai');
    }
}
