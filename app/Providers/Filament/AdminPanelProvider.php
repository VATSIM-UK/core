<?php

namespace App\Providers\Filament;

use App\Filament\Admin\Pages\Dashboard;
use App\Filament\Widgets\AccountInfoWidget;
use App\Http\Middleware\AdminPanelFilamentAccessMiddleware;
use App\Http\Middleware\DenyIfBanned;
use App\Http\Middleware\MandatoryTwoFactor;
use App\Http\Middleware\TrackInactivity;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('app')
            ->path('admin')
            ->colors([
                'primary' => '#25ADE3',
            ])
            ->discoverResources(in: app_path('Filament/Admin/Resources'), for: 'App\\Filament\\Admin\\Resources')
            ->discoverPages(in: app_path('Filament/Admin/Pages'), for: 'App\\Filament\\Admin\\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Admin/Widgets'), for: 'App\\Filament\\Admin\\Widgets')
            ->widgets([
                AccountInfoWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                TrackInactivity::class,
                MandatoryTwoFactor::class,
                DenyIfBanned::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                AdminPanelFilamentAccessMiddleware::class,
            ], isPersistent: true)
            ->brandLogo(asset('images/branding/vatsimuk_blackblue.png'))
            ->darkModeBrandLogo(asset('images/branding/vatsimuk_whiteblue.png'))
            ->brandName('VATSIM UK')
            ->favicon(asset('images/favicon.png'))
            ->navigationGroups([
                NavigationGroup::make('Technology'),
            ])
            ->viteTheme('resources/assets/css/tailwind.css')
            ->navigationItems([
                NavigationItem::make('Training Panel')
                    ->url(fn () => route('filament.training.pages.dashboard'))
                    ->icon('heroicon-o-academic-cap')
                    ->visible(fn () => request()->user()->hasPermissionTo('training.access')),
                NavigationItem::make('Horizon')
                    ->group('Technology')
                    ->icon('heroicon-o-bars-arrow-down')
                    ->url(fn () => route('horizon.index'))
                    ->visible(fn () => request()->user()->can('viewHorizon')),
                NavigationItem::make('Telescope')
                    ->group('Technology')
                    ->icon('heroicon-o-magnifying-glass')
                    ->url(fn () => route('telescope'))
                    ->visible(fn () => request()->user()->can('viewTelescope')),
                NavigationItem::make('Log Viewer')
                    ->group('Technology')
                    ->icon('heroicon-o-document-text')
                    ->url(fn () => route('log-viewer.index'))
                    ->visible(fn () => request()->user()->can('viewLogViewer')),
            ])
            ->renderHook(
                PanelsRenderHook::TOPBAR_LOGO_AFTER,
                fn (): string => app()->environment('local')
                ? '<div style="position: absolute; left: 50%; transform: translateX(-50%); color: #ef4444; font-weight: 600; pointer-events: none;">Development environment</div>'
                : '',
            );
    }
}
