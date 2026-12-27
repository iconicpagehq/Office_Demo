<?php

/*
|--------------------------------------------------------------------------
| Mobile App API — admin portal modules
|--------------------------------------------------------------------------
|
| Required from inside the `v1/admin` (role:admin) group in appapi.php, BEFORE
| its own routes so that `leads/trash` is not read as `leads/{lead}`.
|
| These point at the web app's controllers; `app_envelope` gives their replies
| the app's { success, data, message } shape.
|
*/

use App\Http\Controllers\Api;
use App\Http\Controllers\AppApi\Admin\TeamTaskController;
use App\Http\Controllers\InvoicePaymentController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\LeadEmailController;
use App\Http\Controllers\LeadFollowupController;
use App\Http\Controllers\LeadSegmentController;
use App\Http\Controllers\MarketingCampaignController;
use App\Http\Controllers\MarketingDashboardController;
use App\Http\Controllers\MarketingReportController;
use App\Http\Controllers\MarketingSuppressionController;
use App\Http\Controllers\MarketingTemplateController;
use App\Http\Controllers\RecurringInvoiceTemplateController;
use App\Http\Controllers\TaskController;
use Illuminate\Support\Facades\Route;

// Team & Task Pool
Route::get('team', [TeamTaskController::class, 'index']);
Route::get('team/{user}/tasks', [TeamTaskController::class, 'tasks'])->whereNumber('user');

Route::middleware('app_envelope')->group(function () {
    // ---- Lead management ---------------------------------------------------
    Route::get('followups', [LeadFollowupController::class, 'calendar']);
    Route::get('leads/trash', [Api\LeadController::class, 'trash']);
    Route::post('leads/{id}/restore', [Api\LeadController::class, 'restore'])->whereNumber('id');
    Route::delete('leads/{id}/force', [Api\LeadController::class, 'forceDelete'])->whereNumber('id');
    Route::post('leads/bulk-reassign', [LeadController::class, 'bulkReassign']);
    Route::post('leads/import', [LeadController::class, 'bulkImportStore']);
    Route::post('leads/{lead}/reassign', [LeadController::class, 'reassign'])->whereNumber('lead');

    Route::get('lead-segments', [LeadSegmentController::class, 'index']);
    Route::get('lead-segments/fields', [LeadSegmentController::class, 'create']);
    Route::post('lead-segments/preview', [LeadSegmentController::class, 'preview']);
    Route::post('lead-segments', [LeadSegmentController::class, 'store']);
    Route::put('lead-segments/{segment}', [LeadSegmentController::class, 'update'])->whereNumber('segment');
    Route::delete('lead-segments/{segment}', [LeadSegmentController::class, 'destroy'])->whereNumber('segment');

    // ---- WhatsApp ----------------------------------------------------------
    Route::prefix('wa')->group(function () {
        Route::get('dashboard', [Api\WaDashboardController::class, 'index']);
        Route::get('status', [Api\WaSettingsController::class, 'status']);
        Route::get('qr', [Api\WaSettingsController::class, 'qr']);
        Route::post('reconnect', [Api\WaSettingsController::class, 'reconnect']);
        Route::post('logout', [Api\WaSettingsController::class, 'logout']);
        Route::get('connection-logs', [Api\WaSettingsController::class, 'logs']);

        Route::get('conversations', [Api\WaConversationController::class, 'index']);
        Route::get('conversations/{conversation}', [Api\WaConversationController::class, 'show'])->whereNumber('conversation');
        Route::patch('conversations/{conversation}', [Api\WaConversationController::class, 'update'])->whereNumber('conversation');
        Route::delete('conversations/{conversation}', [Api\WaConversationController::class, 'destroy'])->whereNumber('conversation');
        Route::post('conversations/{conversation}/link-lead', [Api\WaConversationController::class, 'linkLead'])->whereNumber('conversation');
        Route::post('conversations/{conversation}/messages', [Api\WaConversationMessageController::class, 'store'])->whereNumber('conversation');
        Route::post('conversations/{conversation}/messages/media', [Api\WaConversationMessageController::class, 'storeMedia'])->whereNumber('conversation');
        Route::post('conversations/{conversation}/notes', [Api\WaNoteController::class, 'store'])->whereNumber('conversation');
        Route::delete('conversations/{conversation}/notes/{note}', [Api\WaNoteController::class, 'destroy'])->whereNumber('conversation')->whereNumber('note');
        Route::post('conversations/{conversation}/tags', [Api\WaChatTagController::class, 'attach'])->whereNumber('conversation');
        Route::delete('conversations/{conversation}/tags/{tag}', [Api\WaChatTagController::class, 'detach'])->whereNumber('conversation')->whereNumber('tag');
        Route::post('conversations/{conversation}/followups', [Api\WaFollowupController::class, 'store'])->whereNumber('conversation');

        Route::post('messages/{message}/retry', [Api\WaConversationMessageController::class, 'retry'])->whereNumber('message');
        Route::get('messages/{message}/media', [Api\WaMessageMediaController::class, 'show'])->whereNumber('message');
        Route::get('followups', [Api\WaFollowupController::class, 'index']);

        Route::get('tags', [Api\WaChatTagController::class, 'index']);
        Route::post('tags', [Api\WaChatTagController::class, 'store']);
        Route::delete('tags/{tag}', [Api\WaChatTagController::class, 'destroy'])->whereNumber('tag');

        Route::get('contacts', [Api\WaContactController::class, 'index']);
        Route::get('contacts/{contact}', [Api\WaContactController::class, 'show'])->whereNumber('contact');
        Route::patch('contacts/{contact}', [Api\WaContactController::class, 'update'])->whereNumber('contact');
        Route::post('contacts/{contact}/link-lead', [Api\WaContactController::class, 'linkLead'])->whereNumber('contact');

        Route::get('quick-replies', [Api\WaTemplateController::class, 'shortcuts']);
        Route::get('templates', [Api\WaTemplateController::class, 'index']);
        Route::post('templates', [Api\WaTemplateController::class, 'store']);
        Route::patch('templates/{template}', [Api\WaTemplateController::class, 'update'])->whereNumber('template');
        Route::delete('templates/{template}', [Api\WaTemplateController::class, 'destroy'])->whereNumber('template');
        Route::get('templates/{template}/preview', [Api\WaTemplateController::class, 'preview'])->whereNumber('template');

        Route::get('campaigns', [Api\WaCampaignController::class, 'index']);
        Route::post('campaigns/preview', [Api\WaCampaignController::class, 'preview']);
        Route::post('campaigns', [Api\WaCampaignController::class, 'store']);
        Route::get('campaigns/{campaign}', [Api\WaCampaignController::class, 'show'])->whereNumber('campaign');
        Route::patch('campaigns/{campaign}', [Api\WaCampaignController::class, 'update'])->whereNumber('campaign');
        Route::delete('campaigns/{campaign}', [Api\WaCampaignController::class, 'destroy'])->whereNumber('campaign');
        Route::post('campaigns/{campaign}/start', [Api\WaCampaignController::class, 'start'])->whereNumber('campaign');
        Route::post('campaigns/{campaign}/pause', [Api\WaCampaignController::class, 'pause'])->whereNumber('campaign');
        Route::post('campaigns/{campaign}/resume', [Api\WaCampaignController::class, 'resume'])->whereNumber('campaign');
        Route::post('campaigns/{campaign}/cancel', [Api\WaCampaignController::class, 'cancel'])->whereNumber('campaign');
    });

    Route::get('leads/{lead}/whatsapp/messages', [Api\WaLeadWhatsappController::class, 'messages'])->whereNumber('lead');
    Route::post('leads/{lead}/whatsapp', [Api\WaLeadWhatsappController::class, 'send'])->whereNumber('lead');
    Route::post('leads/{lead}/whatsapp/media', [Api\WaLeadWhatsappController::class, 'sendMedia'])->whereNumber('lead');

    // ---- Email marketing ---------------------------------------------------
    Route::prefix('marketing')->group(function () {
        Route::get('dashboard', [MarketingDashboardController::class, 'index']);
        Route::get('reports', [MarketingReportController::class, 'index']);

        Route::get('templates', [MarketingTemplateController::class, 'index']);
        Route::get('templates/form-data', [MarketingTemplateController::class, 'create']);
        Route::post('templates/assist', [MarketingTemplateController::class, 'assist']);
        Route::post('templates', [MarketingTemplateController::class, 'store']);
        Route::get('templates/{template}', [MarketingTemplateController::class, 'edit'])->whereNumber('template');
        Route::put('templates/{template}', [MarketingTemplateController::class, 'update'])->whereNumber('template');
        Route::delete('templates/{template}', [MarketingTemplateController::class, 'destroy'])->whereNumber('template');

        Route::get('campaigns', [MarketingCampaignController::class, 'index']);
        Route::get('campaigns/quick', [MarketingCampaignController::class, 'quick']);
        Route::get('campaigns/form-data', [MarketingCampaignController::class, 'create']);
        Route::post('campaigns/preview', [MarketingCampaignController::class, 'preview']);
        Route::post('campaigns', [MarketingCampaignController::class, 'store']);
        Route::get('campaigns/{campaign}', [MarketingCampaignController::class, 'show'])->whereNumber('campaign');
        Route::put('campaigns/{campaign}', [MarketingCampaignController::class, 'update'])->whereNumber('campaign');
        Route::delete('campaigns/{campaign}', [MarketingCampaignController::class, 'destroy'])->whereNumber('campaign');
        Route::get('campaigns/{campaign}/progress', [MarketingCampaignController::class, 'progress'])->whereNumber('campaign');
        Route::post('campaigns/{campaign}/send', [MarketingCampaignController::class, 'sendNow'])->whereNumber('campaign');
        Route::post('campaigns/{campaign}/pause', [MarketingCampaignController::class, 'pause'])->whereNumber('campaign');
        Route::post('campaigns/{campaign}/resume', [MarketingCampaignController::class, 'resume'])->whereNumber('campaign');

        Route::get('suppressions', [MarketingSuppressionController::class, 'index']);
        Route::post('suppressions', [MarketingSuppressionController::class, 'store']);
        Route::delete('suppressions/{suppression}', [MarketingSuppressionController::class, 'destroy'])->whereNumber('suppression');

        // Email to hand-picked leads, outside a campaign.
        Route::get('lead-email/templates', [LeadEmailController::class, 'templates']);
        Route::post('lead-email/preview', [LeadEmailController::class, 'preview']);
        Route::post('lead-email/test', [LeadEmailController::class, 'test']);
        Route::post('lead-email/send', [LeadEmailController::class, 'send']);
    });

    // ---- Task Pool (the web screen's counters, tabs and filters) -----------
    Route::get('task-pool', [TaskController::class, 'index']);
    Route::post('tasks/{task}/delegate', [TaskController::class, 'delegate'])->whereNumber('task');
    Route::post('tasks/{task}/escalate', [TaskController::class, 'escalate'])->whereNumber('task');
    Route::post('tasks/{task}/rework', [TaskController::class, 'rework'])->whereNumber('task');
    Route::post('tasks/{task}/review/submit', [TaskController::class, 'submitForReview'])->whereNumber('task');
    Route::post('tasks/{task}/review/decide', [TaskController::class, 'decideReview'])->whereNumber('task');
    Route::post('tasks/{task}/collaborators', [TaskController::class, 'addCollaborator'])->whereNumber('task');
    Route::delete('tasks/{task}/collaborators/{collaborator}', [TaskController::class, 'removeCollaborator'])->whereNumber('task')->whereNumber('collaborator');
    Route::delete('tasks/{task}/comments/{comment}', [TaskController::class, 'deleteComment'])->whereNumber('task')->whereNumber('comment')->scopeBindings();
    Route::post('tasks/{task}/attachments', [TaskController::class, 'uploadAttachment'])->whereNumber('task');
    Route::get('tasks/{task}/attachments/{attachment}', [TaskController::class, 'downloadAttachment'])->whereNumber('task')->whereNumber('attachment')->scopeBindings();
    Route::delete('tasks/{task}/attachments/{attachment}', [TaskController::class, 'deleteAttachment'])->whereNumber('task')->whereNumber('attachment')->scopeBindings();

    // ---- Invoice extras ----------------------------------------------------
    Route::get('invoices/{invoice}/whatsapp', [Api\WaInvoiceWhatsappController::class, 'messages'])->whereNumber('invoice');
    Route::post('invoices/{invoice}/whatsapp', [Api\WaInvoiceWhatsappController::class, 'send'])->whereNumber('invoice');
    Route::delete('invoice-payments/{payment}', [InvoicePaymentController::class, 'destroy'])->whereNumber('payment');

    Route::get('recurring-invoices', [RecurringInvoiceTemplateController::class, 'index']);
    Route::get('recurring-invoices/form-data', [RecurringInvoiceTemplateController::class, 'create']);
    Route::post('recurring-invoices', [RecurringInvoiceTemplateController::class, 'store']);
    Route::get('recurring-invoices/{template}', [RecurringInvoiceTemplateController::class, 'show'])->whereNumber('template');
    Route::put('recurring-invoices/{template}', [RecurringInvoiceTemplateController::class, 'update'])->whereNumber('template');
    Route::delete('recurring-invoices/{template}', [RecurringInvoiceTemplateController::class, 'destroy'])->whereNumber('template');
    Route::post('recurring-invoices/{template}/toggle', [RecurringInvoiceTemplateController::class, 'toggle'])->whereNumber('template');
    Route::post('recurring-invoices/{template}/generate', [RecurringInvoiceTemplateController::class, 'generate'])->whereNumber('template');
});
