<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\TipoProducto;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class TipoProductoPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:TipoProducto');
    }

    public function view(AuthUser $authUser, TipoProducto $tipoProducto): bool
    {
        return $authUser->can('View:TipoProducto');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:TipoProducto');
    }

    public function update(AuthUser $authUser, TipoProducto $tipoProducto): bool
    {
        return $authUser->can('Update:TipoProducto');
    }

    public function delete(AuthUser $authUser, TipoProducto $tipoProducto): bool
    {
        return $authUser->can('Delete:TipoProducto');
    }

    public function restore(AuthUser $authUser, TipoProducto $tipoProducto): bool
    {
        return $authUser->can('Restore:TipoProducto');
    }

    public function forceDelete(AuthUser $authUser, TipoProducto $tipoProducto): bool
    {
        return $authUser->can('ForceDelete:TipoProducto');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:TipoProducto');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:TipoProducto');
    }

    public function replicate(AuthUser $authUser, TipoProducto $tipoProducto): bool
    {
        return $authUser->can('Replicate:TipoProducto');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:TipoProducto');
    }
}
