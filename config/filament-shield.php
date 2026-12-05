<?php

declare(strict_types=1);
use App\Filament\Pages\ActualizacionPage;
use App\Filament\Pages\Escritorio;
use App\Filament\Pages\TipoDeNegocioPage;
use App\Filament\Resources\Creditos\CreditoResource;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;

return [

    /*
    |--------------------------------------------------------------------------
    | Shield Resource
    |--------------------------------------------------------------------------
    |
    | Here you may configure the built-in role management resource. You can
    | customize the URL, choose whether to show model paths, group it under
    | a cluster, and decide which permission tabs to display.
    |
    */

    'shield_resource' => [
        'slug'            => 'shield/roles',
        'show_model_path' => true,
        'cluster'         => null,
        'tabs'            => [
            'pages'              => true,
            'widgets'            => true,
            'resources'          => true,
            'custom_permissions' => false,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Multi-Tenancy
    |--------------------------------------------------------------------------
    |
    | When your application supports teams, Shield will automatically detect
    | and configure the tenant model during setup. This enables tenant-scoped
    | roles and permissions throughout your application.
    |
    */

    'tenant_model' => null,

    /*
    |--------------------------------------------------------------------------
    | User Model
    |--------------------------------------------------------------------------
    |
    | This value contains the class name of your user model. This model will
    | be used for role assignments and must implement the HasRoles trait
    | provided by the Spatie\Permission package.
    |
    */

    'auth_provider_model' => 'App\\Models\\User',

    /*
    |--------------------------------------------------------------------------
    | Super Admin
    |--------------------------------------------------------------------------
    |
    | Here you may define a super admin that has unrestricted access to your
    | application. You can choose to implement this via Laravel's gate system
    | or as a traditional role with all permissions explicitly assigned.
    |
    */

    /*
    | El super admin se define POR GATE y no sincronizando permisos.
    |
    | Con `define_via_gate => false`, super_admin es un rol que tiene los 161
    | permisos copiados. El día que se agrega un Resource y alguien olvida
    | correr `shield:generate`, el super admin deja de ver esa pantalla y no
    | hay ningún error que lo explique. Por gate, siempre pasa: es lo que la
    | palabra "super" promete.
    */
    'super_admin' => [
        'enabled'         => true,
        'name'            => 'super_admin',
        'define_via_gate' => true,
        /*
         * En la copia de consulta (POS_ESPEJO) el super_admin va DESPUÉS:
         * así la negación de escrituras de AppServiceProvider también le
         * aplica (4-dic-2026). Tiene todos los permisos asignados igual.
         */
        'intercept_gate' => env('POS_ESPEJO', false) ? 'after' : 'before',
    ],

    /*
    |--------------------------------------------------------------------------
    | Panel User
    |--------------------------------------------------------------------------
    |
    | When enabled, Shield will create a basic panel user role that can be
    | assigned to users who should have access to your Filament panels but
    | don't need any specific permissions beyond basic authentication.
    |
    */

    'panel_user' => [
        'enabled' => true,
        'name'    => 'panel_user',
    ],

    /*
    |--------------------------------------------------------------------------
    | Permission Builder
    |--------------------------------------------------------------------------
    |
    | You can customize how permission keys are generated to match your
    | preferred naming convention and organizational standards. Shield uses
    | these settings when creating permission names from your resources.
    |
    | Supported formats: snake, kebab, pascal, camel, upper_snake, lower_snake
    |
    */

    'permissions' => [
        'separator' => ':',
        'case'      => 'pascal',
        'generate'  => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Policies
    |--------------------------------------------------------------------------
    |
    | Shield can automatically generate Laravel policies for your resources.
    | When merge is enabled, the methods below will be combined with any
    | resource-specific methods you define in the resources section.
    |
    */

    'policies' => [
        'path'     => app_path('Policies'),
        'merge'    => true,
        'generate' => true,
        'methods'  => [
            'viewAny', 'view', 'create', 'update', 'delete', 'restore',
            'forceDelete', 'forceDeleteAny', 'restoreAny', 'replicate', 'reorder',
        ],
        'single_parameter_methods' => [
            'viewAny',
            'create',
            'deleteAny',
            'forceDeleteAny',
            'restoreAny',
            'reorder',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Localization
    |--------------------------------------------------------------------------
    |
    | Shield supports multiple languages out of the box. When enabled, you
    | can provide translated labels for permissions to create a more
    | localized experience for your international users.
    |
    */

    'localization' => [
        'enabled' => false,
        'key'     => 'filament-shield::filament-shield.resource_permission_prefixes_labels',
    ],

    /*
    |--------------------------------------------------------------------------
    | Resources
    |--------------------------------------------------------------------------
    |
    | Here you can fine-tune permissions for specific Filament resources.
    | Use the 'manage' array to override the default policy methods for
    | individual resources, giving you granular control over permissions.
    |
    */

    'resources' => [
        'subject' => 'model',
        'manage'  => [
            RoleResource::class => [
                'viewAny',
                'view',
                'create',
                'update',
                'delete',
            ],
        ],
        'exclude' => [
            /*
             * Créditos (5-dic-2026) muestra clientes, pero lo controlan sus
             * propios permisos (Ver:Credito, Abonar:Credito, Anular:Abono),
             * no los de editar clientes.
             */
            CreditoResource::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Pages
    |--------------------------------------------------------------------------
    |
    | Most Filament pages only require view permissions. Pages listed in the
    | exclude array will be skipped during permission generation and won't
    | appear in your role management interface.
    |
    */

    'pages' => [
        'subject' => 'class',
        'prefix'  => 'view',
        'exclude' => [
            /*
             * La portada la ve cualquiera que entre: es donde se le avisa a la
             * cajera que la caja está cerrada. Cerrarla con permiso sería
             * dejar a alguien recién logueado mirando una pantalla vacía.
             */
            Escritorio::class,

            /*
             * Solo super_admin, por canAccess(). Un permiso asignable desde la
             * UI de roles no serviría de nada y haría creer que la dueña puede
             * cambiar el tipo de negocio (13-oct-2026).
             */
            TipoDeNegocioPage::class,

            // Dueña y soporte, por canAccess() (5-dic-2026).
            ActualizacionPage::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Widgets
    |--------------------------------------------------------------------------
    |
    | Like pages, widgets typically only need view permissions. Add widgets
    | to the exclude array if you don't want them to appear in your role
    | management interface.
    |
    */

    'widgets' => [
        'subject' => 'class',
        'prefix'  => 'view',
        'exclude' => [
            AccountWidget::class,
            FilamentInfoWidget::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Custom Permissions
    |--------------------------------------------------------------------------
    |
    | Sometimes you need permissions that don't map to resources, pages, or
    | widgets. Define any custom permissions here and they'll be available
    | when editing roles in your application.
    |
    */

    'custom_permissions' => [
        /*
         * Anular una venta cobrada NO es un permiso de recurso: la venta no se
         * edita ni se borra (§8.4), se anula con motivo. Es una acción aparte
         * y por eso necesita su propio permiso — la cajera cobra, pero anular
         * una venta ya emitida es de la dueña.
         */
        'Anular:Venta' => 'Anular una venta cobrada',

        // Inventario y gastos (13-oct-2026): mismas reglas que la venta. Lo
        // registrado no se edita; se anula o se ajusta con motivo.
        'Anular:Entrada'     => 'Anular una entrada de mercadería',
        'Ajustar:Existencia' => 'Ajustar la existencia a lo contado',
        'Anular:Gasto'       => 'Anular un gasto registrado',

        // Devolver parte de una venta (4-dic-2026): saca efectivo de la caja
        // y, con factura, emite nota de crédito. Es de la dueña.
        'Devolver:Venta' => 'Devolver productos de una venta',

        // Contar un turno que se cerró solo a las 11:59 p. m. (4-dic-2026).
        // Quien lo abrió puede contarlo siempre; con esto, también la dueña.
        'Revisar:CajaSesion' => 'Administrar todas las cajas: ver sus ventas y cortes, contar y cerrar turnos ajenos',

        // Venta al crédito y abonos (5-dic-2026). La cajera fía y recibe
        // abonos; anular un abono es del administrador y de la dueña.
        'Ver:Credito'    => 'Ver las cuentas de crédito y su estado de cuenta',
        'Abonar:Credito' => 'Recibir abonos a una cuenta de crédito',
        'Anular:Abono'   => 'Anular un abono (vuelve a subir lo que debe el cliente)',
    ],

    /*
    |--------------------------------------------------------------------------
    | Entity Discovery
    |--------------------------------------------------------------------------
    |
    | By default, Shield only looks for entities in your default Filament
    | panel. Enable these options if you're using multiple panels and want
    | Shield to discover entities across all of them.
    |
    */

    'discovery' => [
        'discover_all_resources' => false,
        'discover_all_widgets'   => false,
        'discover_all_pages'     => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Role Policy
    |--------------------------------------------------------------------------
    |
    | Shield can automatically register a policy for role management itself.
    | This lets you control who can manage roles using Laravel's built-in
    | authorization system. Requires a RolePolicy class in your app.
    |
    */

    'register_role_policy' => true,

];
