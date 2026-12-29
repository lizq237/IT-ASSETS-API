<?php

use App\Http\Controllers\AssetController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BrandController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeviceTokenController;
use App\Http\Controllers\LocationController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\TenantController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

// Rutas públicas

Route::post('/login', [AuthController::class, 'login'])->name('login');

// Rutas protegidas (requieren token Bearer)

Route::middleware('auth:sanctum')->group(function () {

    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);

    // Catálogos (Categorías, Marcas, Ubicaciones) — LECTURA | Cualquier usuario autenticado
    Route::get('/categories', [CategoryController::class, 'index']);
    Route::get('/categories/{id}', [CategoryController::class, 'show']);

    Route::get('/brands', [BrandController::class, 'index']);
    Route::get('/brands/{id}', [BrandController::class, 'show']);

    Route::get('/locations', [LocationController::class, 'index']);
    Route::get('/locations/{id}', [LocationController::class, 'show']);

    // Categorías — ESCRITURA | Solo admin_ti
    Route::middleware('role:admin_ti')->group(function () {
        Route::post('/categories', [CategoryController::class, 'store']);
        Route::put('/categories/{id}', [CategoryController::class, 'update']);
        Route::delete('/categories/{id}', [CategoryController::class, 'destroy']);

        Route::post('/brands', [BrandController::class, 'store']);
        Route::put('/brands/{id}', [BrandController::class, 'update']);
        Route::delete('/brands/{id}', [BrandController::class, 'destroy']);

        Route::post('/locations', [LocationController::class, 'store']);
        Route::put('/locations/{id}', [LocationController::class, 'update']);
        Route::delete('/locations/{id}', [LocationController::class, 'destroy']);
    });

    // Equipos (Assets) — LECTURA | Cualquier usuario autenticado (admin_ti, técnico, empleado)
    // HU-09 / Tarea #95: equipos asignados al usuario autenticado.
    Route::get('/employee/assets', [AssetController::class, 'employeeAssets']);
    Route::post('/employee/tickets', [TicketController::class, 'store']);
    Route::get('/tickets/{id}/evidence', [TicketController::class, 'getEvidence']); // COnsulta evidencia

    Route::get('/tickets', [TicketController::class, 'index'])->middleware('role:admin_ti,tecnico');

    Route::patch('/tickets/{id}/status', [TicketController::class, 'updateStatus'])
    ->middleware('role:admin_ti,tecnico');

    Route::post('/employee/fcm-token', [DeviceTokenController::class, 'store']);
    Route::delete('/employee/fcm-token', [DeviceTokenController::class, 'destroy']);
    Route::get('/employee/tickets/{id}', [TicketController::class, 'employeeTicket'])
        ->where('id', '[0-9a-fA-F]{24}');
    Route::get('/employee/tickets', [TicketController::class, 'employeeTickets']);
    Route::post('/tickets/{id}/comments', [TicketController::class, 'addComment']);
    Route::patch('/tickets/{id}/assign', [TicketController::class, 'assign'])->middleware('role:admin_ti');

    Route::get('/assets', [AssetController::class, 'index']);
    Route::get('/assets/{id}/history', [AssetController::class, 'history'])->middleware('role:admin_ti,tecnico,responsable');
    Route::get('/reports/export/pdf', [ReportController::class, 'exportPdf'])->middleware('role:admin_ti');
    // #32: Exportación de reportes CSV
    Route::get('/reports/export/csv', [ReportController::class, 'exportCsv'])
    ->middleware('role:admin_ti');

    Route::get('/assets/{id}', [AssetController::class, 'show']);

    // Equipos (Assets) — ESCRITURA | admin_ti
    Route::middleware('role:admin_ti')->group(function () {
        Route::post('/assets', [AssetController::class, 'store']);
        Route::put('/assets/{id}', [AssetController::class, 'update']);
        Route::delete('/assets/{id}', [AssetController::class, 'destroy']);
        Route::post('/assets/{id}/assign', [AssetController::class, 'assign']);
    });

    // Equipos (Assets) — ESCRITURA / GESTIÓN
    // El admin_ti puede todo. El técnico solo puede cambiar el estado de lo que tiene asignado.
    Route::middleware('role:admin_ti,tecnico')->group(function () {
        Route::patch('/assets/{id}/status', [AssetController::class, 'updateStatus']);
    });

    // Organizaciones y alta de tenants
    // Solo super_admin (exclusivo, no admin_ti)
    Route::middleware('role:super_admin')->group(function () {
        Route::get('/organizaciones', [OrganizationController::class, 'index']);
        Route::post('/register-tenant', [TenantController::class, 'store']);
        Route::delete('/organizaciones/{organization}', [OrganizationController::class, 'destroy']);
    });

    // Usuarios de la organización — solo admin_ti
    Route::middleware('role:admin_ti')->group(function () {
        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store']);
        Route::delete('/users/{id}', [UserController::class, 'destroy']);
    });

    Route::get('/dashboard/resumen', [DashboardController::class, 'resumen']);
    // #38: métricas de la organización.
    Route::get('/dashboard/stats', [DashboardController::class, 'stats'])
    ->middleware('role:admin_ti');

    // #38: métricas globales.
    Route::get('/superadmin/stats', [DashboardController::class, 'superadminStats'])
    ->middleware('role:super_admin');

    Route::get('/audit-logs', [\App\Http\Controllers\AuditLogController::class, 'index'])->middleware('role:admin_ti,super_admin');
});
