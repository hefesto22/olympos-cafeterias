<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\CajaSesion;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class CajaSesionPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:CajaSesion');
    }

    public function view(AuthUser $authUser, CajaSesion $cajaSesion): bool
    {
        return $authUser->can('View:CajaSesion');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:CajaSesion');
    }

    public function update(AuthUser $authUser, CajaSesion $cajaSesion): bool
    {
        return $authUser->can('Update:CajaSesion');
    }

    public function delete(AuthUser $authUser, CajaSesion $cajaSesion): bool
    {
        return $authUser->can('Delete:CajaSesion');
    }

    public function restore(AuthUser $authUser, CajaSesion $cajaSesion): bool
    {
        return $authUser->can('Restore:CajaSesion');
    }

    public function forceDelete(AuthUser $authUser, CajaSesion $cajaSesion): bool
    {
        return $authUser->can('ForceDelete:CajaSesion');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:CajaSesion');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:CajaSesion');
    }

    public function replicate(AuthUser $authUser, CajaSesion $cajaSesion): bool
    {
        return $authUser->can('Replicate:CajaSesion');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:CajaSesion');
    }
}
