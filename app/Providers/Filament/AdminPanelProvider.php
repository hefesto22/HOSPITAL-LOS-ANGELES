<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\Navegacion\GrupoDelMenu;
use App\Filament\Navegacion\MenuLateral;
use App\Filament\Pages\CuentasAbiertas;
use App\Filament\Resources\Presupuestos\Pages\EditPresupuesto;
use App\Filament\Resources\TurnosDeCaja\Pages\ListTurnosDeCaja;
use App\Models\BrandingSetting;
use App\Models\TurnoDeCaja;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Throwable;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            // Path '/' = panel en la raíz. URLs limpias: /, /login, /dashboard, /users.
            // El sistema es 100% panel admin, sin frontend público (decisión de la plantilla).
            ->path('/')
            ->login()
            ->profile()
            // ── Branding dinámico desde BrandingSetting ─────────────────────
            // Cada proyecto que herede la plantilla configura su logo,
            // favicon y color desde el panel sin tocar código.
            ->brandName(fn (): string => env('APP_BRAND_NAME', config('app.name', 'Olympo')))
            ->brandLogo(fn (): ?string => self::brandingValue('logoUrl'))
            ->darkModeBrandLogo(fn (): ?string => self::brandingValue('logoUrl'))
            ->brandLogoHeight('2.5rem')
            ->favicon(fn (): ?string => self::brandingValue('faviconUrl'))
            ->colors([
                'primary' => self::primaryColorPalette(),
            ])
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): HtmlString => self::hojaDeEstilos())
            /*
             * La tabla «Formas de venta y precios» del producto: el
             * repetidor de Filament no deja poner un `<style>` adentro.
             */
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): View => view('filament.forms.partials.estilos-formas-de-venta'))
            /*
             * Las tarjetas del buscador de «Agregar a la cuenta» (2-dic-2026)
             * y de «Agregar» en la cotización, que es el mismo buscador
             * (3-dic-2026): solo en esas dos pantallas.
             */
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): View => view('filament.forms.partials.estilos-buscador-de-la-cuenta'),
                scopes: [CuentasAbiertas::class, EditPresupuesto::class],
            )
            /*
             * Los botones «Bien» y «Mal» de cada corte y sus ventanas
             * (2-ene-2027): solo en «Turnos de caja».
             */
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): View => view('filament.turnos.estilos'),
                scopes: [ListTurnosDeCaja::class],
            )
            /*
             * «Revisá tu cierre»: la franja roja arriba de cualquier
             * pantalla, para quien tiene un corte marcado mal. La campana
             * sola se pasa por alto.
             */
            ->renderHook(PanelsRenderHook::CONTENT_START, fn (): View => view('filament.turnos.por-corregir', [
                'turnos' => TurnoDeCaja::porCorregirDe(Auth::id()),
            ]))
            /*
             * ─────────────────────────────────────────────────────────
             * EL MENÚ VA EN ORDEN DE USO, NO ALFABÉTICO
             * ─────────────────────────────────────────────────────────
             *
             * Sin esta lista Filament ordena los grupos como se le da la
             * gana —por el primer recurso que descubre— y el menú salía
             * con «Filament Shield» arriba de todo.
             *
             * Los grupos, su orden, su color y cuáles empiezan recogidos
             * salen de `GrupoDelMenu`; el menú compacto y el buscador, de
             * `MenuLateral` (11-nov-2026). Cada Resource dice su grupo con
             * `GrupoDelMenu::X->value`, nunca con el texto escrito a mano.
             */
            ->navigationGroups(GrupoDelMenu::grupos())
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): View => MenuLateral::estilos())
            ->renderHook(PanelsRenderHook::SIDEBAR_NAV_START, fn (): View => MenuLateral::buscador())
            ->sidebarWidth('16rem')
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            /*
             * El escritorio es `App\Filament\Pages\Escritorio` (21-oct-2026),
             * que lo encuentra `discoverPages`. El `Dashboard` de Filament
             * ya no se registra: los dos viven en «/» y competirían por la
             * misma ruta.
             */
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->plugins([
                /*
                 * Roles va donde va: junto a usuarios y a la bitácora, con
                 * un candado propio (el escudo es de «Seguros y convenios»).
                 */
                FilamentShieldPlugin::make()
                    ->navigationGroup(GrupoDelMenu::Seguridad->value)
                    ->navigationSort(2)
                    ->navigationIcon(Heroicon::OutlinedLockClosed)
                    ->activeNavigationIcon(Heroicon::LockClosed),
            ])
            ->databaseNotifications()
            ->databaseNotificationsPolling('30s')
            ->globalSearchKeyBindings(['command+k', 'ctrl+k'])
            ->sidebarCollapsibleOnDesktop();
    }

    /**
     * ─────────────────────────────────────────────────────────────────
     * 🔴 LO QUE SE TECLEA EN UN BUSCADOR SE VE EN MAYÚSCULAS
     * ─────────────────────────────────────────────────────────────────
     *
     * Todo el catálogo del hospital se guarda en mayúsculas —§10.4, y
     * `CampoMayusculas` ya hace que se vean así mientras se escriben—.
     * El hueco era el buscador de los desplegables: ahí se tecleaba
     * «proporfol» en minúscula contra una lista de PROPOFOL, y la
     * pantalla parecía estar hablando de otra cosa.
     *
     * Es SOLO visual, igual que en `CampoMayusculas`: lo que viaja al
     * servidor es lo tecleado, y la búsqueda ignora mayúsculas y tildes.
     * Nadie deja de encontrar nada por esto.
     *
     * ─────────────────────────────────────────────────────────────────
     * POR QUÉ ACÁ Y NO EN `resources/css/app.css`
     * ─────────────────────────────────────────────────────────────────
     *
     * Porque el CSS del proyecto hay que compilarlo, y una regla de tres
     * líneas que exige acordarse de correr el build es una regla que un
     * día no está. Esto viaja con el panel y no depende de ningún paso.
     *
     * ⚠️ La clase la pone Filament, no nosotros: `fi-select-input-search-ctn`
     * es el contenedor del buscador del desplegable (v5.7). Si una
     * actualización la renombra, esto deja de aplicar —se ve minúscula
     * otra vez— y no rompe nada más.
     *
     * Desde el 6-dic-2026 también el buscador de cada tabla, el buscador
     * de arriba y los campos de «Escaneá el código o escribí el nombre»
     * (clase `sihla-mayusculas`). Mauricio: «cuando se busca cosas como
     * "te" lo busca en minúscula; todo debe de ser en mayúscula». El
     * texto de ayuda (placeholder) queda como está: es una instrucción,
     * no algo tecleado.
     *
     * Viaja también el candado ámbar de «Cerrar turno» (11-nov-2026): el
     * botón es gris para no pelear con «Abrir cuenta», y el candado es lo
     * que avisa, en Cuentas abiertas y en Caja, que hay un turno abierto.
     */
    private static function hojaDeEstilos(): HtmlString
    {
        return new HtmlString(
            '<style>.fi-select-input-search-ctn input,.fi-ta-search-field input,'
            .'.fi-global-search-field input,input.sihla-mayusculas{text-transform:uppercase}'
            .'.fi-select-input-search-ctn input::placeholder,.fi-ta-search-field input::placeholder,'
            .'.fi-global-search-field input::placeholder,input.sihla-mayusculas::placeholder'
            .'{text-transform:none}'
            .'.sihla-boton-turno .fi-icon{color:var(--warning-500)}</style>'
        );
    }

    /**
     * Lee un atributo del singleton BrandingSetting con tolerancia a errores.
     *
     * Si la migración aún no se ha corrido (por ejemplo, durante el primer
     * `migrate` del setup), evitamos que Filament muera intentando leer
     * la tabla. En ese caso retornamos null y Filament usa su default.
     */
    private static function brandingValue(string $atributo): ?string
    {
        try {
            $valor = BrandingSetting::current()->{$atributo} ?? null;

            return is_string($valor) && $valor !== '' ? $valor : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Genera la paleta de colores para Filament a partir del color
     * primario configurado en BrandingSetting. Si falla, usa Amber.
     *
     * @return array<int|string, string>
     */
    private static function primaryColorPalette(): array
    {
        try {
            $hex = BrandingSetting::current()->primary_color;

            if (is_string($hex) && preg_match('/^#[0-9a-f]{6}$/i', $hex) === 1) {
                return Color::hex($hex);
            }
        } catch (Throwable) {
            // Tabla aún no migrada; usamos default.
        }

        return Color::Amber;
    }
}
