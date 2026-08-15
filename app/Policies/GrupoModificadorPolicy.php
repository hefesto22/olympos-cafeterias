<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\GrupoModificador;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class GrupoModificadorPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:GrupoModificador');
    }

    public function view(AuthUser $authUser, GrupoModificador $grupoModificador): bool
    {
        return $authUser->can('View:GrupoModificador');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:GrupoModificador');
    }

    public function update(AuthUser $authUser, GrupoModificador $grupoModificador): bool
    {
        return $authUser->can('Update:GrupoModificador');
    }

    public function delete(AuthUser $authUser, GrupoModificador $grupoModificador): bool
    {
        return $authUser->can('Delete:GrupoModificador');
    }

    public function restore(AuthUser $authUser, GrupoModificador $grupoModificador): bool
    {
        return $authUser->can('Restore:GrupoModificador');
    }

    public function forceDelete(AuthUser $authUser, GrupoModificador $grupoModificador): bool
    {
        return $authUser->can('ForceDelete:GrupoModificador');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:GrupoModificador');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:GrupoModificador');
    }

    public function replicate(AuthUser $authUser, GrupoModificador $grupoModificador): bool
    {
        return $authUser->can('Replicate:GrupoModificador');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:GrupoModificador');
    }
}
