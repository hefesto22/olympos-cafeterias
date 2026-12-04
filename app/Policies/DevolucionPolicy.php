<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Devolucion;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class DevolucionPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:Devolucion');
    }

    public function view(AuthUser $authUser, Devolucion $devolucion): bool
    {
        return $authUser->can('View:Devolucion');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:Devolucion');
    }

    public function update(AuthUser $authUser, Devolucion $devolucion): bool
    {
        return $authUser->can('Update:Devolucion');
    }

    public function delete(AuthUser $authUser, Devolucion $devolucion): bool
    {
        return $authUser->can('Delete:Devolucion');
    }

    public function restore(AuthUser $authUser, Devolucion $devolucion): bool
    {
        return $authUser->can('Restore:Devolucion');
    }

    public function forceDelete(AuthUser $authUser, Devolucion $devolucion): bool
    {
        return $authUser->can('ForceDelete:Devolucion');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:Devolucion');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:Devolucion');
    }

    public function replicate(AuthUser $authUser, Devolucion $devolucion): bool
    {
        return $authUser->can('Replicate:Devolucion');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:Devolucion');
    }
}
