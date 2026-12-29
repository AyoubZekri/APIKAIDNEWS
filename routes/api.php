<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\RoleSectionController;
use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Api\ProgramController;
use App\Http\Controllers\Api\ProgramTemplateController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login']);

// "Has anything changed?": one number read from a file, no login check (nothing private in it); the lists reload when it moves
Route::get('/alerts/version', fn () => response()->json(['version' => \App\Services\AlertsVersion::current()]));

// One task's conversation: "has it changed?" (an open chat asks every few seconds; nothing private in it)
Route::get('/tasks/chat-version', [TaskController::class, 'chatVersion']);

// «الاستقبال»: "has anything changed?" for a member or the desk (only a number)
Route::get('/reception/version', [App\Http\Controllers\Api\ReceptionController::class, 'version']);

Route::middleware('auth:sanctum')->group(function () {
    // The Android app's phone: its Firebase token (null: signed out, no more notifications)
    Route::post('/me/push-token', [App\Http\Controllers\Api\PushTokenController::class, 'store']);

    // «الشبكة البرامجية»: the week's grid, one's own day, the activities, the slots
    Route::get('/program/week', [ProgramController::class, 'week']);
    Route::get('/program/mine', [ProgramController::class, 'mine']);
    Route::post('/program/entries/create', [ProgramController::class, 'storeEntry']);
    Route::post('/program/entries/update', [ProgramController::class, 'updateEntry']);
    Route::post('/program/entries/delete', [ProgramController::class, 'destroyEntry']);
    Route::post('/program/members/order', [ProgramController::class, 'orderMembers']);
    Route::get('/program/members/services', [ProgramController::class, 'services']);
    Route::post('/program/slots', [ProgramController::class, 'saveSlots']);
    Route::post('/program/parked/restore', [ProgramController::class, 'restoreParked']);
    Route::post('/program/parked/delete', [ProgramController::class, 'discardParked']);
    // The templates (Ramadan, summer…) and the seasons they are applied in
    Route::get('/program/templates', [ProgramTemplateController::class, 'index']);
    Route::post('/program/templates/save', [ProgramTemplateController::class, 'save']);
    Route::post('/program/templates/delete', [ProgramTemplateController::class, 'destroy']);
    Route::post('/program/seasons/preview', [ProgramTemplateController::class, 'preview']);
    Route::post('/program/seasons/apply', [ProgramTemplateController::class, 'apply']);
    Route::post('/program/seasons/update', [ProgramTemplateController::class, 'updateSeason']);
    Route::post('/program/seasons/delete', [ProgramTemplateController::class, 'destroySeason']);

    // Tasks (OEO's home page) and appointments: the member's own (and the conversation), the management's
    Route::get('/tasks/mine', [TaskController::class, 'mine']);
    Route::get('/tasks', [TaskController::class, 'index']);
    Route::get('/tasks/templates', [TaskController::class, 'templates']);
    Route::get('/tasks/upcoming', [TaskController::class, 'upcoming']);
    Route::get('/tasks/users', [TaskController::class, 'users']);
    Route::post('/tasks/create', [TaskController::class, 'store']);
    Route::post('/tasks/update', [TaskController::class, 'update']);
    Route::post('/tasks/status', [TaskController::class, 'status']);
    Route::post('/tasks/templates/toggle', [TaskController::class, 'toggle']);
    Route::post('/tasks/delete', [TaskController::class, 'destroy']);
    Route::post('/tasks/delete-many', [TaskController::class, 'destroyMany']);
    Route::post('/tasks/seen', [TaskController::class, 'seen']);
    Route::get('/tasks/messages', [TaskController::class, 'messages']);
    Route::post('/tasks/messages/update', [\App\Http\Controllers\Api\TaskController::class, 'editMessage']);
    Route::post('/tasks/messages/delete', [\App\Http\Controllers\Api\TaskController::class, 'deleteMessage']);
    Route::post('/tasks/messages/send', [TaskController::class, 'send']);

    // «الاستقبال»: the desk's visitors, and a member's answer
    Route::get('/reception', [App\Http\Controllers\Api\ReceptionController::class, 'index']);
    Route::get('/reception/members', [App\Http\Controllers\Api\ReceptionController::class, 'members']);
    Route::get('/reception/mine', [App\Http\Controllers\Api\ReceptionController::class, 'mine']);
    Route::post('/reception/create', [App\Http\Controllers\Api\ReceptionController::class, 'store']);
    Route::post('/reception/remind', [App\Http\Controllers\Api\ReceptionController::class, 'remind']);
    Route::post('/reception/transfer', [App\Http\Controllers\Api\ReceptionController::class, 'transfer']);
    Route::post('/reception/update', [App\Http\Controllers\Api\ReceptionController::class, 'update']);
    Route::post('/reception/delete', [App\Http\Controllers\Api\ReceptionController::class, 'destroy']);
    Route::post('/reception/answer', [App\Http\Controllers\Api\ReceptionController::class, 'answer']);
    // «كلمات المرور»: the team's shared accounts (the passwords encrypted, one revealed at a time)
    Route::get('/passwords', [App\Http\Controllers\Api\SharedPasswordController::class, 'index']);
    Route::post('/passwords/reveal', [App\Http\Controllers\Api\SharedPasswordController::class, 'reveal']);
    Route::post('/passwords/create', [App\Http\Controllers\Api\SharedPasswordController::class, 'store']);
    Route::post('/passwords/update', [App\Http\Controllers\Api\SharedPasswordController::class, 'update']);
    Route::post('/passwords/delete', [App\Http\Controllers\Api\SharedPasswordController::class, 'destroy']);
    // «تقويم التغطيات»: each day's coverages in the program's grid (member × slot), each an appointment's task, and their evaluation
    Route::get('/coverages', [App\Http\Controllers\Api\CoverageController::class, 'index']);
    Route::post('/coverages/create', [App\Http\Controllers\Api\CoverageController::class, 'store']);
    Route::post('/coverages/update', [App\Http\Controllers\Api\CoverageController::class, 'update']);
    Route::post('/coverages/delete', [App\Http\Controllers\Api\CoverageController::class, 'destroy']);
    Route::post('/coverages/evaluate', [App\Http\Controllers\Api\CoverageController::class, 'evaluate']);

    // «العتاد» and «عمليات العتاد» (OEO's)
    Route::get('/equipments', [App\Http\Controllers\Api\EquipmentController::class, 'index']);
    Route::post('/equipments/create', [App\Http\Controllers\Api\EquipmentController::class, 'store']);
    Route::post('/equipments/update', [App\Http\Controllers\Api\EquipmentController::class, 'update']);
    Route::post('/equipments/delete', [App\Http\Controllers\Api\EquipmentController::class, 'destroy']);
    Route::get('/equipment-operations', [App\Http\Controllers\Api\EquipmentOperationController::class, 'index']);
    Route::get('/equipment-operations/due', [App\Http\Controllers\Api\EquipmentOperationController::class, 'due']);
    Route::post('/equipment-operations/create', [App\Http\Controllers\Api\EquipmentOperationController::class, 'store']);
    Route::post('/equipment-operations/update', [App\Http\Controllers\Api\EquipmentOperationController::class, 'update']);
    Route::post('/equipment-operations/delete', [App\Http\Controllers\Api\EquipmentOperationController::class, 'destroy']);
    Route::post('/equipment-operations/return', [App\Http\Controllers\Api\EquipmentOperationController::class, 'returnEquipment']);
    Route::post('/equipment-operations/undo-return', [App\Http\Controllers\Api\EquipmentOperationController::class, 'undoReturnEquipment']);

    // «المالية» (OEO's): payments and expenses, purchases on credit, funds and their movements, debts
    Route::get('/finance/members', [\App\Http\Controllers\Api\PaymentController::class, 'members']);
    Route::get('/funds', [\App\Http\Controllers\Api\FundController::class, 'index']);
    Route::post('/funds/create', [\App\Http\Controllers\Api\FundController::class, 'store']);
    Route::post('/funds/update', [\App\Http\Controllers\Api\FundController::class, 'update']);
    Route::post('/funds/delete', [\App\Http\Controllers\Api\FundController::class, 'destroy']);
    Route::get('/transactions', [\App\Http\Controllers\Api\FundTransactionController::class, 'index']);
    Route::post('/transactions/create', [\App\Http\Controllers\Api\FundTransactionController::class, 'store']);
    Route::post('/transactions/delete', [\App\Http\Controllers\Api\FundTransactionController::class, 'destroy']);
    Route::get('/payments', [\App\Http\Controllers\Api\PaymentController::class, 'index']);
    Route::post('/payments/create', [\App\Http\Controllers\Api\PaymentController::class, 'store']);
    Route::post('/payments/update', [\App\Http\Controllers\Api\PaymentController::class, 'update']);
    Route::post('/payments/delete', [\App\Http\Controllers\Api\PaymentController::class, 'destroy']);
    Route::post('/payments/return', [\App\Http\Controllers\Api\PaymentController::class, 'returnPayment']);
    Route::post('/payments/transferable', [\App\Http\Controllers\Api\PaymentController::class, 'setTransferable']);
    Route::post('/payments/transfer', [\App\Http\Controllers\Api\PaymentController::class, 'transfer']);
    Route::post('/payments/transfer-all', [\App\Http\Controllers\Api\PaymentController::class, 'transferAll']);
    Route::get('/payments/credit', [\App\Http\Controllers\Api\CreditPurchaseController::class, 'index']);
    Route::post('/payments/credit/create', [\App\Http\Controllers\Api\CreditPurchaseController::class, 'store']);
    Route::post('/payments/credit/update', [\App\Http\Controllers\Api\CreditPurchaseController::class, 'update']);
    Route::post('/payments/credit/delete', [\App\Http\Controllers\Api\CreditPurchaseController::class, 'destroy']);
    Route::post('/payments/credit/pay', [\App\Http\Controllers\Api\CreditPurchaseController::class, 'pay']);
    Route::post('/payments/credit/payments/delete', [\App\Http\Controllers\Api\CreditPurchaseController::class, 'destroyPayment']);
    Route::get('/debts', [\App\Http\Controllers\Api\DebtController::class, 'index']);
    Route::post('/debts/create', [\App\Http\Controllers\Api\DebtController::class, 'store']);
    Route::post('/debts/update', [\App\Http\Controllers\Api\DebtController::class, 'update']);
    Route::post('/debts/delete', [\App\Http\Controllers\Api\DebtController::class, 'destroy']);
    Route::post('/debts/repay', [\App\Http\Controllers\Api\DebtController::class, 'repay']);
    Route::post('/debts/repayments/delete', [\App\Http\Controllers\Api\DebtController::class, 'destroyRepayment']);

    // «النقل والقهوة»: a member's transport paid or coffee sold, and the kinds of coffee
    Route::get('/transport-coffee', [\App\Http\Controllers\Api\TransportCoffeeController::class, 'index']);
    Route::post('/transport-coffee/create', [\App\Http\Controllers\Api\TransportCoffeeController::class, 'store']);
    Route::post('/transport-coffee/update', [\App\Http\Controllers\Api\TransportCoffeeController::class, 'update']);
    Route::post('/transport-coffee/pay', [\App\Http\Controllers\Api\TransportCoffeeController::class, 'pay']);
    Route::post('/transport-coffee/delete', [\App\Http\Controllers\Api\TransportCoffeeController::class, 'destroy']);
    Route::post('/coffee-types/create', [\App\Http\Controllers\Api\TransportCoffeeController::class, 'storeType']);
    Route::post('/coffee-types/update', [\App\Http\Controllers\Api\TransportCoffeeController::class, 'updateType']);
    Route::post('/coffee-types/delete', [\App\Http\Controllers\Api\TransportCoffeeController::class, 'destroyType']);
    // «الانشغالات»: everyone writes and sees their own; view = all, reply = state and answer, delete
    Route::get('/feedback', [\App\Http\Controllers\Api\FeedbackController::class, 'index']);
    Route::post('/feedback/create', [\App\Http\Controllers\Api\FeedbackController::class, 'store']);
    Route::post('/feedback/update', [\App\Http\Controllers\Api\FeedbackController::class, 'update']);
    Route::post('/feedback/delete', [\App\Http\Controllers\Api\FeedbackController::class, 'destroy']);
    Route::post('/feedback/reply', [\App\Http\Controllers\Api\FeedbackController::class, 'reply']);

    // «الغيابات»: one's own requests; with «approve» all of them, accepted or refused
    Route::get('/absences', [\App\Http\Controllers\Api\AbsenceController::class, 'index']);
    Route::get('/absences/alerts', [\App\Http\Controllers\Api\AbsenceController::class, 'alerts']);
    Route::post('/absences/create', [\App\Http\Controllers\Api\AbsenceController::class, 'store']);
    Route::post('/absences/record', [\App\Http\Controllers\Api\AbsenceController::class, 'record']);
    Route::post('/absences/update', [\App\Http\Controllers\Api\AbsenceController::class, 'update']);
    Route::post('/absences/attach', [\App\Http\Controllers\Api\AbsenceController::class, 'attach']);
    Route::post('/absences/delete', [\App\Http\Controllers\Api\AbsenceController::class, 'destroy']);
    Route::post('/absences/decide', [\App\Http\Controllers\Api\AbsenceController::class, 'decide']);
    // «الإشهارات»
    Route::get('/ads', [\App\Http\Controllers\Api\AdvertisementController::class, 'index']);
    Route::post('/ads/create', [\App\Http\Controllers\Api\AdvertisementController::class, 'store']);
    Route::post('/ads/update', [\App\Http\Controllers\Api\AdvertisementController::class, 'update']);
    Route::post('/ads/delete', [\App\Http\Controllers\Api\AdvertisementController::class, 'destroy']);
    Route::post('/ads/pay', [\App\Http\Controllers\Api\AdvertisementController::class, 'pay']);
    Route::get('/ads/receivables', [\App\Http\Controllers\Api\AdvertisementController::class, 'receivables']);
    Route::get('/ads/file', [\App\Http\Controllers\Api\AdvertisementController::class, 'file']);
    // «الحقيبة المؤسسية الرقمية»: documents, links and notes
    Route::get('/bag', [\App\Http\Controllers\Api\BagController::class, 'index']);
    Route::get('/bag/file', [\App\Http\Controllers\Api\BagController::class, 'file']);
    Route::post('/bag/create', [\App\Http\Controllers\Api\BagController::class, 'store']);
    Route::post('/bag/update', [\App\Http\Controllers\Api\BagController::class, 'update']);
    Route::post('/bag/delete', [\App\Http\Controllers\Api\BagController::class, 'destroy']);
    // «سجلّ الوفاء والتحفيز»
    Route::get('/honors', [\App\Http\Controllers\Api\HonorController::class, 'index']);
    Route::get('/honors/options', [\App\Http\Controllers\Api\HonorController::class, 'options']);
    Route::post('/honors/create', [\App\Http\Controllers\Api\HonorController::class, 'store']);
    Route::post('/honors/update', [\App\Http\Controllers\Api\HonorController::class, 'update']);
    Route::post('/honors/delete', [\App\Http\Controllers\Api\HonorController::class, 'destroy']);
    // «الاجتماعات»
    Route::get('/meetings', [\App\Http\Controllers\Api\MeetingController::class, 'index']);
    Route::post('/meetings/create', [\App\Http\Controllers\Api\MeetingController::class, 'store']);
    Route::post('/meetings/update', [\App\Http\Controllers\Api\MeetingController::class, 'update']);
    Route::post('/meetings/delete', [\App\Http\Controllers\Api\MeetingController::class, 'destroy']);

    Route::get('/user', [AuthController::class, 'user']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // Roles
    Route::get('/roles', [RoleController::class, 'index']);
    Route::post('/roles/create', [RoleController::class, 'store']);
    Route::post('/roles/show', [RoleController::class, 'show']);
    Route::post('/roles/update', [RoleController::class, 'update']);
    Route::post('/roles/delete', [RoleController::class, 'destroy']);
    // The roles page's sections
    Route::get('/role-sections', [RoleSectionController::class, 'index']);
    Route::post('/role-sections/create', [RoleSectionController::class, 'store']);
    Route::post('/role-sections/update', [RoleSectionController::class, 'update']);
    Route::post('/role-sections/delete', [RoleSectionController::class, 'destroy']);
    Route::post('/role-sections/move', [RoleSectionController::class, 'move']);

    // Users: the members and their accounts (one table)
    Route::get('/users', [UserController::class, 'index']);
    Route::post('/users/create', [UserController::class, 'store']);
    Route::post('/users/show', [UserController::class, 'show']);
    Route::post('/users/update', [UserController::class, 'update']);
    Route::post('/users/password', [UserController::class, 'password']);
    Route::post('/users/password/generate', [UserController::class, 'generatePassword']);
    Route::post('/users/permissions', [UserController::class, 'permissions']);
    Route::post('/users/delete', [UserController::class, 'destroy']);

});
