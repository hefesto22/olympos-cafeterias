<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Entrada;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class EntradaPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:Entrada');
    }

    public function view(AuthUser $authUser, Entrada $registro): bool
    {
        return $authUser->can('View:Entrada');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:Entrada');
    }

    public function update(AuthUser $authUser, Entrada $registro): bool
    {
        return $authUser->can('Update:Entrada');
    }

    public function delete(AuthUser $authUser, Entrada $registro): bool
    {
        return $authUser->can('Delete:Entrada');
    }

    public function restore(AuthUser $authUser, Entrada $registro): bool
    {
        return $authUser->can('Restore:Entrada');
    }

    public function forceDelete(AuthUser $authUser, Entrada $registro): bool
    {
        return $authUser->can('ForceDelete:Entrada');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:Entrada');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:Entrada');
    }

    public function replicate(AuthUser $authUser, Entrada $registro): bool
    {
        return $authUser->can('Replicate:Entrada');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:Entrada');
    }
}
