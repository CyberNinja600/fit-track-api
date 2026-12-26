<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\FitTrackUserController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\MasterLoginController;
use App\Http\Controllers\ProgramController;
use App\Http\Controllers\ProgramDetailsController;
use App\Http\Controllers\ProviderConfigController;
use App\Http\Controllers\RoleTemplateController;
use App\Http\Controllers\ServiceProviderController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\TrainerController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/lookup', [AuthController::class, 'lookup']);
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/refresh', [AuthController::class, 'refresh']);

    Route::middleware('auth:api')->group(function () {
        Route::get('/user', [AuthController::class, 'user'])->middleware('not_locked');
        Route::post('/logout', [AuthController::class, 'logout']);
    });
});

Route::middleware(['auth:api', 'not_locked'])->group(function () {
    // Service providers
    Route::apiResource('service-providers', ServiceProviderController::class);

    // FitTrack users
    Route::get('fittrack-users', [FitTrackUserController::class, 'index']);
    Route::get('fittrack-users/{id}', [FitTrackUserController::class, 'show']);
    Route::post('fittrack-users', [FitTrackUserController::class, 'store']);
    Route::put('fittrack-users/{id}', [FitTrackUserController::class, 'update']);
    Route::delete('fittrack-users/{id}', [FitTrackUserController::class, 'destroy']);
    Route::post('fittrack-users/{id}/lock', [FitTrackUserController::class, 'lock']);
    Route::post('fittrack-users/{id}/unlock', [FitTrackUserController::class, 'unlock']);

    // Staff
    Route::get('staff', [StaffController::class, 'index']);
    Route::post('staff', [StaffController::class, 'store']);
    Route::put('staff/{id}', [StaffController::class, 'update']);
    Route::delete('staff/{id}', [StaffController::class, 'destroy']);
    Route::post('staff/{id}/lock', [StaffController::class, 'lock']);
    Route::post('staff/{id}/unlock', [StaffController::class, 'unlock']);
    Route::post('staff/{id}/reset-password', [StaffController::class, 'resetPassword']);

    // Provider config
    Route::get('provider-config/{id}', [ProviderConfigController::class, 'show']);
    Route::put('provider-config/{id}', [ProviderConfigController::class, 'update']);

    // Members
    Route::get('members', [MemberController::class, 'index']);
    Route::post('members', [MemberController::class, 'store']);
    Route::delete('members/{id}', [MemberController::class, 'destroy']);
    Route::post('members/add-to-provider', [MemberController::class, 'addToProvider']);
    Route::post('members/remove-from-provider', [MemberController::class, 'removeFromProvider']);
    Route::post('members/assign-trainer', [MemberController::class, 'assignTrainer']);

    // Trainer actions
    Route::get('trainers', [TrainerController::class, 'index']);
    Route::post('trainer/assign-program', [TrainerController::class, 'assignProgram']);
    Route::post('trainer/assign-sub-trainer', [TrainerController::class, 'assignSubTrainer']);

    // Role templates
    Route::get('role-templates', [RoleTemplateController::class, 'index']);
    Route::post('role-templates', [RoleTemplateController::class, 'store']);
    Route::put('role-templates/{id}', [RoleTemplateController::class, 'update']);
    Route::delete('role-templates/{id}', [RoleTemplateController::class, 'destroy']);

    // Programs
    Route::get('programs', [ProgramController::class, 'index']);
    Route::get('program-details/list', [ProgramDetailsController::class, 'index']);
    Route::post('/program', [ProgramController::class, 'create']);
    Route::get('/program', [ProgramController::class, 'read']);
    Route::post('/program/update', [ProgramController::class, 'update']);
    Route::delete('/program', [ProgramController::class, 'delete']);

    Route::post('/program-details', [ProgramDetailsController::class, 'create']);
    Route::get('/program-details', [ProgramDetailsController::class, 'read']);
    Route::post('/program-details/update', [ProgramDetailsController::class, 'update']);
    Route::delete('/program-details', [ProgramDetailsController::class, 'delete']);
});

Route::middleware(['auth:api', 'not_locked'])->post('master-login', [MasterLoginController::class, 'login']);
