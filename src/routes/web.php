<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\LicenseController;
use App\Http\Controllers\VersionController;
use App\Http\Controllers\LocaleController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    if (auth()->check()) {
        return redirect()->route('dashboard');
    }
    return redirect()->route('login');
});

Route::get('/dashboard', function () {
    return Inertia::render('Dashboard');
})->middleware(['auth', 'verified', '2fa'])->name('dashboard');

Route::middleware(['auth', '2fa'])->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // License routes
    Route::get('/license', [LicenseController::class, 'index'])->name('license.index');
    Route::post('/license/request-silver', [LicenseController::class, 'requestSilverLicense'])->name('license.request-silver');
    Route::post('/license/validate', [LicenseController::class, 'validateLicense'])->name('license.validate');
    Route::post('/license/activate', [LicenseController::class, 'activate'])->name('license.activate');
    Route::post('/license/check-status', [LicenseController::class, 'checkLicenseStatus'])->name('license.check-status');
    Route::post('/license/buy-gold', [LicenseController::class, 'buyGold'])->name('license.buy-gold');
    Route::post('/license/claim-gold', [LicenseController::class, 'claimGold'])->name('license.claim-gold');
    Route::post('/license/cancel-gold', [LicenseController::class, 'cancelGold'])->name('license.cancel-gold');

    // Version check routes
    Route::get('/api/version/check', [VersionController::class, 'check'])->name('api.version.check');
    Route::get('/api/version/refresh', [VersionController::class, 'refresh'])->name('api.version.refresh');
    Route::get('/api/version/current', [VersionController::class, 'current'])->name('api.version.current');
    Route::get('/api/version/changelog', [VersionController::class, 'changelog'])->name('api.version.changelog');

    // Two-Factor Authentication routes
    Route::get('/profile/2fa', [\App\Http\Controllers\TwoFactorController::class, 'index'])->name('profile.2fa.index');
    Route::get('/profile/2fa/enable', [\App\Http\Controllers\TwoFactorController::class, 'enable'])->name('profile.2fa.enable');
    Route::post('/profile/2fa/confirm', [\App\Http\Controllers\TwoFactorController::class, 'confirm'])->name('profile.2fa.confirm');
    Route::post('/profile/2fa/disable', [\App\Http\Controllers\TwoFactorController::class, 'disable'])->name('profile.2fa.disable');

    // Mailing Lists
    Route::resource('mailing-lists', \App\Http\Controllers\MailingListController::class);
    Route::post('mailing-lists/{mailing_list}/generate-api-key', [\App\Http\Controllers\MailingListController::class, 'generateApiKey'])->name('mailing-lists.generate-api-key');
    Route::post('mailing-lists/{mailing_list}/test-webhook', [\App\Http\Controllers\MailingListController::class, 'testWebhook'])->name('mailing-lists.test-webhook');
    Route::post('mailing-lists/{mailing_list}/copy', [\App\Http\Controllers\MailingListController::class, 'copy'])->name('mailing-lists.copy');
    Route::resource('sms-lists', \App\Http\Controllers\SmsListController::class)->except(['show']);
    Route::post('sms-lists/{sms_list}/generate-api-key', [\App\Http\Controllers\SmsListController::class, 'generateApiKey'])->name('sms-lists.generate-api-key');
    Route::post('sms-lists/{sms_list}/test-webhook', [\App\Http\Controllers\SmsListController::class, 'testWebhook'])->name('sms-lists.test-webhook');
    Route::post('sms-lists/{sms_list}/copy', [\App\Http\Controllers\SmsListController::class, 'copy'])->name('sms-lists.copy');


    // Subscribers
    Route::get('subscribers/import', [\App\Http\Controllers\SubscriberController::class, 'importForm'])->name('subscribers.import');
    Route::post('subscribers/import', [\App\Http\Controllers\SubscriberController::class, 'import'])->name('subscribers.import.store');
    Route::post('subscribers/import/preview', [\App\Http\Controllers\SubscriberController::class, 'importPreview'])->name('subscribers.import.preview');

    // Export of the subscriber table. POST because "select all in list" can
    // hand over more ids than a query string holds.
    Route::post('subscribers/export', [\App\Http\Controllers\SubscriberExportController::class, 'export'])->name('subscribers.export');

    // Get all subscriber IDs from a list (for Select All functionality)
    Route::get('subscribers/list-ids', [\App\Http\Controllers\SubscriberController::class, 'getListSubscriberIds'])->name('subscribers.list-ids');

    // Subscriber Bulk Actions (must be before resource to avoid route conflict)
    Route::post('subscribers/bulk-delete', [\App\Http\Controllers\SubscriberController::class, 'bulkDelete'])->name('subscribers.bulk-delete');
    Route::post('subscribers/bulk-move', [\App\Http\Controllers\SubscriberController::class, 'bulkMove'])->name('subscribers.bulk-move');
    Route::post('subscribers/bulk-status', [\App\Http\Controllers\SubscriberController::class, 'bulkChangeStatus'])->name('subscribers.bulk-status');
    Route::post('subscribers/bulk-copy', [\App\Http\Controllers\SubscriberController::class, 'bulkCopy'])->name('subscribers.bulk-copy');
    Route::post('subscribers/bulk-add-to-list', [\App\Http\Controllers\SubscriberController::class, 'bulkAddToList'])->name('subscribers.bulk-add-to-list');
    Route::post('subscribers/bulk-delete-from-list', [\App\Http\Controllers\SubscriberController::class, 'bulkDeleteFromList'])->name('subscribers.bulk-delete-from-list');

    Route::resource('subscribers', \App\Http\Controllers\SubscriberController::class);

    // Subscriber Tags
    Route::post('subscribers/{subscriber}/tags', [\App\Http\Controllers\SubscriberController::class, 'syncTags'])->name('subscribers.tags.sync');
    Route::post('subscribers/{subscriber}/tags/{tag}', [\App\Http\Controllers\SubscriberController::class, 'attachTag'])->name('subscribers.tags.attach');
    Route::delete('subscribers/{subscriber}/tags/{tag}', [\App\Http\Controllers\SubscriberController::class, 'detachTag'])->name('subscribers.tags.detach');

    // Advanced single subscriber delete (with list selection and GDPR)
    Route::post('subscribers/{subscriber}/advanced-delete', [\App\Http\Controllers\SubscriberController::class, 'advancedDelete'])->name('subscribers.advanced-delete');

    // Erasure requests (GDPR), for the account owner
    Route::get('erasure-requests', [\App\Http\Controllers\ErasureRequestController::class, 'index'])->name('erasure-requests.index');
    Route::post('erasure-requests', [\App\Http\Controllers\ErasureRequestController::class, 'store'])->name('erasure-requests.store');
    Route::get('erasure-requests/{erasureRequest}/preview', [\App\Http\Controllers\ErasureRequestController::class, 'preview'])->name('erasure-requests.preview');
    Route::post('erasure-requests/{erasureRequest}/erase', [\App\Http\Controllers\ErasureRequestController::class, 'erase'])->name('erasure-requests.erase');
    Route::post('erasure-requests/{erasureRequest}/dismiss', [\App\Http\Controllers\ErasureRequestController::class, 'dismiss'])->name('erasure-requests.dismiss');

    // Quick add subscriber to CRM as lead
    Route::post('subscribers/{subscriber}/add-to-crm', [\App\Http\Controllers\SubscriberController::class, 'addToCrm'])->name('subscribers.add-to-crm');

    // "Do not write" one-to-one flag; list subscriptions stay as they are
    Route::post('subscribers/{subscriber}/do-not-contact', [\App\Http\Controllers\SubscriberController::class, 'setDoNotContact'])->name('subscribers.do-not-contact');

    // Groups & Tags
    Route::resource('groups', \App\Http\Controllers\ContactListGroupController::class)->except(['show']);
    Route::resource('tags', \App\Http\Controllers\TagController::class)->except(['create', 'edit', 'show']);
    // Saved dynamic segments
    Route::post('segments/preview', [\App\Http\Controllers\SegmentController::class, 'preview'])->name('segments.preview');
    Route::resource('segments', \App\Http\Controllers\SegmentController::class)->except(['show']);

    // Templates & Messages
    // Inserts routes must be defined before resource to avoid conflict
    Route::prefix('templates/inserts')->name('inserts.')->group(function () {
        Route::get('/', [\App\Http\Controllers\InsertController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\InsertController::class, 'store'])->name('store');
        Route::put('/{template}', [\App\Http\Controllers\InsertController::class, 'update'])->name('update');
        Route::delete('/{template}', [\App\Http\Controllers\InsertController::class, 'destroy'])->name('destroy');
        Route::get('/variables', [\App\Http\Controllers\InsertController::class, 'variables'])->name('variables');
    });
    Route::resource('templates', \App\Http\Controllers\TemplateController::class)->except(['show']);
    Route::get('templates/{template}/preview', [\App\Http\Controllers\TemplateController::class, 'preview'])->name('templates.preview');
    Route::post('templates/{template}/duplicate', [\App\Http\Controllers\TemplateController::class, 'duplicate'])->name('templates.duplicate');
    Route::get('templates/{template}/export', [\App\Http\Controllers\TemplateController::class, 'export'])->name('templates.export');
    Route::post('templates/import', [\App\Http\Controllers\TemplateController::class, 'import'])->name('templates.import');

    // Template Builder API
    Route::prefix('api/templates')->name('api.templates.')->group(function () {
        Route::post('{template}/structure', [\App\Http\Controllers\TemplateBuilderController::class, 'saveStructure'])->name('structure');
        Route::post('compile', [\App\Http\Controllers\TemplateBuilderController::class, 'compile'])->name('compile');
        Route::post('upload-image', [\App\Http\Controllers\TemplateBuilderController::class, 'uploadImage'])->name('upload-image');
        Route::post('{template}/thumbnail', [\App\Http\Controllers\TemplateBuilderController::class, 'generateThumbnail'])->name('thumbnail');
        Route::get('block-defaults', [\App\Http\Controllers\TemplateBuilderController::class, 'getBlockDefaults'])->name('block-defaults');
        Route::post('upload-thumbnail', [\App\Http\Controllers\TemplateBuilderController::class, 'uploadThumbnail'])->name('upload-thumbnail');
        Route::get('proxy-image', [\App\Http\Controllers\ImageProxyController::class, 'proxy'])->name('proxy-image');
    });

    // Template AI API
    Route::prefix('api/templates/ai')->name('api.templates.ai.')->group(function () {
        Route::post('generate-content', [\App\Http\Controllers\TemplateAiController::class, 'generateContent'])->name('content');
        Route::post('generate-section', [\App\Http\Controllers\TemplateAiController::class, 'generateSection'])->name('section');
        Route::post('generate-message-content', [\App\Http\Controllers\TemplateAiController::class, 'generateMessageContent'])->name('message-content');
        Route::post('improve-text', [\App\Http\Controllers\TemplateAiController::class, 'improveText'])->name('improve');
        Route::post('generate-subject', [\App\Http\Controllers\TemplateAiController::class, 'generateSubject'])->name('subject');
        Route::post('generate-sms-content', [\App\Http\Controllers\TemplateAiController::class, 'generateSmsContent'])->name('sms-content');
        Route::post('generate-product', [\App\Http\Controllers\TemplateAiController::class, 'generateProductDescription'])->name('product');
        Route::post('suggest-improvements', [\App\Http\Controllers\TemplateAiController::class, 'suggestImprovements'])->name('suggestions');
        Route::get('check', [\App\Http\Controllers\TemplateAiController::class, 'checkAvailability'])->name('check');
    });

    // Active AI Models API (for model selection in AI assistants)
    Route::get('api/ai/active-models', [\App\Http\Controllers\ActiveAiModelsController::class, 'index'])->name('api.ai.active-models');

    // Template Blocks
    Route::resource('template-blocks', \App\Http\Controllers\TemplateBlockController::class)->except(['create', 'edit', 'show']);
    Route::get('api/template-blocks/defaults', [\App\Http\Controllers\TemplateBlockController::class, 'defaults'])->name('api.template-blocks.defaults');

    Route::get('messages/statuses', [\App\Http\Controllers\MessageController::class, 'statuses'])->name('messages.statuses');
    Route::get('messages/recipient-counts', [\App\Http\Controllers\MessageController::class, 'recipientCounts'])->name('messages.recipient-counts');
    Route::get('messages/{message}/stats', [\App\Http\Controllers\MessageController::class, 'stats'])->name('messages.stats');
    Route::get('messages/{message}/stats/all-opens-ids', [\App\Http\Controllers\MessageController::class, 'allOpensSubscriberIds'])->name('messages.all-opens-ids');
    Route::get('messages/{message}/stats/all-clicks-ids', [\App\Http\Controllers\MessageController::class, 'allClicksSubscriberIds'])->name('messages.all-clicks-ids');
    Route::post('messages/test', [\App\Http\Controllers\MessageController::class, 'test'])->name('messages.test');
    Route::post('messages/preview', [\App\Http\Controllers\MessageController::class, 'preview'])->name('messages.preview');
    Route::post('messages/preview-subscribers', [\App\Http\Controllers\MessageController::class, 'previewSubscribers'])->name('messages.preview-subscribers');
    Route::post('messages/{message}/duplicate', [\App\Http\Controllers\MessageController::class, 'duplicate'])->name('messages.duplicate');
    Route::post('messages/{message}/resend', [\App\Http\Controllers\MessageController::class, 'resend'])->name('messages.resend');
    Route::post('messages/{message}/resend-to-failed', [\App\Http\Controllers\MessageController::class, 'resendToFailed'])->name('messages.resend-to-failed');
    Route::post('messages/{message}/toggle-active', [\App\Http\Controllers\MessageController::class, 'toggleActive'])->name('messages.toggle-active');
    Route::get('messages/{message}/queue-schedule-stats', [\App\Http\Controllers\MessageController::class, 'queueScheduleStats'])->name('messages.queue-schedule-stats');
    Route::post('messages/{message}/send-to-missed', [\App\Http\Controllers\MessageController::class, 'sendToMissedRecipients'])->name('messages.send-to-missed');
    Route::post('messages/search-sent', [\App\Http\Controllers\MessageController::class, 'searchSentMessages'])->name('messages.search-sent');
    Route::get('messages/search-crm-contacts', [\App\Http\Controllers\MessageController::class, 'searchCrmContacts'])->name('messages.search-crm-contacts');

    // Custom-field audience builder (available fields, stored values, live estimate)
    Route::get('messages/audience/fields', [\App\Http\Controllers\MessageAudienceController::class, 'fields'])->name('messages.audience.fields');
    Route::get('messages/audience/field-values', [\App\Http\Controllers\MessageAudienceController::class, 'fieldValues'])->name('messages.audience.field-values');
    Route::post('messages/audience/estimate', [\App\Http\Controllers\MessageAudienceController::class, 'estimate'])->name('messages.audience.estimate');
    Route::get('templates/{template}/compiled', [\App\Http\Controllers\TemplateController::class, 'compiled'])->name('templates.compiled');
    Route::resource('messages', \App\Http\Controllers\MessageController::class);
    Route::post('sms/{sms}/toggle-active', [\App\Http\Controllers\SmsController::class, 'toggleActive'])->name('sms.toggle-active');
    Route::post('sms/test', [\App\Http\Controllers\SmsController::class, 'test'])->name('sms.test');
    Route::post('sms/preview', [\App\Http\Controllers\SmsController::class, 'preview'])->name('sms.preview');
    Route::post('sms/preview-subscribers', [\App\Http\Controllers\SmsController::class, 'previewSubscribers'])->name('sms.preview-subscribers');
    Route::resource('sms', \App\Http\Controllers\SmsController::class);
    Route::resource('external-pages', \App\Http\Controllers\Automation\ExternalPageController::class)->except(['show']);

    // Subscription Forms
    Route::resource('forms', \App\Http\Controllers\SubscriptionFormController::class);
    Route::post('forms/{form}/duplicate', [\App\Http\Controllers\SubscriptionFormController::class, 'duplicate'])->name('forms.duplicate');
    Route::get('forms/{form}/code', [\App\Http\Controllers\SubscriptionFormController::class, 'code'])->name('forms.code');
    Route::get('forms/{form}/stats', [\App\Http\Controllers\SubscriptionFormController::class, 'stats'])->name('forms.stats');
    Route::post('forms/{form}/toggle-status', [\App\Http\Controllers\SubscriptionFormController::class, 'toggleStatus'])->name('forms.toggle-status');

    // Form Integrations (webhooks)
    Route::prefix('forms/{form}/integrations')->name('forms.integrations.')->group(function () {
        Route::get('/', [\App\Http\Controllers\FormIntegrationController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\FormIntegrationController::class, 'store'])->name('store');
        Route::put('/{integration}', [\App\Http\Controllers\FormIntegrationController::class, 'update'])->name('update');
        Route::delete('/{integration}', [\App\Http\Controllers\FormIntegrationController::class, 'destroy'])->name('destroy');
        Route::post('/{integration}/test', [\App\Http\Controllers\FormIntegrationController::class, 'test'])->name('test');
    });

    // Email Funnels
    Route::resource('funnels', \App\Http\Controllers\FunnelController::class)->except(['show']);
    Route::post('funnels/{funnel}/duplicate', [\App\Http\Controllers\FunnelController::class, 'duplicate'])->name('funnels.duplicate');
    Route::get('funnels/{funnel}/stats', [\App\Http\Controllers\FunnelController::class, 'stats'])->name('funnels.stats');
    Route::post('funnels/{funnel}/toggle-status', [\App\Http\Controllers\FunnelController::class, 'toggleStatus'])->name('funnels.toggle-status');
    Route::get('funnels/{funnel}/validate', [\App\Http\Controllers\FunnelController::class, 'validate'])->name('funnels.validate');
    Route::post('funnels/{funnel}/export-template', [\App\Http\Controllers\FunnelTemplateController::class, 'export'])->name('funnels.export-template');

    // Funnel Templates
    Route::prefix('funnel-templates')->name('funnel-templates.')->group(function () {
        Route::get('/', [\App\Http\Controllers\FunnelTemplateController::class, 'index'])->name('index');
        Route::get('/api', [\App\Http\Controllers\FunnelTemplateController::class, 'apiList'])->name('api');
        Route::get('/{template}', [\App\Http\Controllers\FunnelTemplateController::class, 'show'])->name('show');
        Route::post('/{template}/use', [\App\Http\Controllers\FunnelTemplateController::class, 'use'])->name('use');
        Route::delete('/{template}', [\App\Http\Controllers\FunnelTemplateController::class, 'destroy'])->name('destroy');
    });

    // Funnel Subscribers Management
    Route::prefix('funnels/{funnel}/subscribers')->name('funnels.subscribers.')->group(function () {
        Route::get('/', [\App\Http\Controllers\FunnelSubscribersController::class, 'index'])->name('index');
        Route::get('/api', [\App\Http\Controllers\FunnelSubscribersController::class, 'apiList'])->name('api');
        Route::get('/{subscriber}', [\App\Http\Controllers\FunnelSubscribersController::class, 'show'])->name('show');
        Route::post('/{subscriber}/pause', [\App\Http\Controllers\FunnelSubscribersController::class, 'pause'])->name('pause');
        Route::post('/{subscriber}/resume', [\App\Http\Controllers\FunnelSubscribersController::class, 'resume'])->name('resume');
        Route::post('/{subscriber}/advance', [\App\Http\Controllers\FunnelSubscribersController::class, 'advance'])->name('advance');
        Route::delete('/{subscriber}', [\App\Http\Controllers\FunnelSubscribersController::class, 'remove'])->name('remove');
    });

    // Funnel Goal Tracking
    Route::prefix('funnels/{funnel}/goals')->name('funnels.goals.')->group(function () {
        Route::get('/stats', [\App\Http\Controllers\FunnelGoalController::class, 'stats'])->name('stats');
        Route::get('/list', [\App\Http\Controllers\FunnelGoalController::class, 'list'])->name('list');
    });

    // Automations (Triggers & Rules)
    Route::resource('automations', \App\Http\Controllers\AutomationController::class)->parameters([
        'automations' => 'automation'
    ])->except(['show']);
    Route::post('automations/{automation}/duplicate', [\App\Http\Controllers\AutomationController::class, 'duplicate'])->name('automations.duplicate');
    Route::post('automations/{automation}/toggle-status', [\App\Http\Controllers\AutomationController::class, 'toggleStatus'])->name('automations.toggle-status');
    Route::get('automations/{automation}/logs', [\App\Http\Controllers\AutomationController::class, 'logs'])->name('automations.logs');
    Route::get('api/automations/stats', [\App\Http\Controllers\AutomationController::class, 'stats'])->name('api.automations.stats');
    Route::post('automations/restore-defaults', [\App\Http\Controllers\AutomationController::class, 'restoreDefaults'])->name('automations.restore-defaults');

    // NetSendo Brain — AI Chat & Settings
    Route::prefix('brain')->name('brain.')->group(function () {
        Route::get('/', [\App\Http\Controllers\BrainPageController::class, 'index'])->name('index');
        Route::get('/settings', [\App\Http\Controllers\BrainPageController::class, 'settings'])->name('settings');
        Route::get('/knowledge', [\App\Http\Controllers\BrainPageController::class, 'knowledge'])->name('knowledge');
        Route::get('/monitor', [\App\Http\Controllers\BrainPageController::class, 'monitor'])->name('monitor');
        Route::get('/guide', [\App\Http\Controllers\BrainPageController::class, 'guide'])->name('guide');

        // Brain Status AJAX (dashboard widget)
        Route::get('/api/status', [\App\Http\Controllers\BrainController::class, 'dashboardStatus'])->name('api.status');

        // Brain Settings AJAX API (session-authenticated, used by Settings.vue)
        Route::put('/api/settings', [\App\Http\Controllers\BrainController::class, 'updateSettings'])->name('api.settings.update');

        // Orchestration Monitor API
        Route::get('/api/monitor', [\App\Http\Controllers\BrainController::class, 'orchestrationMonitor'])->name('api.monitor');
        Route::get('/api/monitor/logs', [\App\Http\Controllers\BrainController::class, 'orchestrationLogs'])->name('api.monitor.logs');
        Route::put('/api/monitor/cron', [\App\Http\Controllers\BrainController::class, 'updateCronSettings'])->name('api.monitor.cron');

        // Telegram Integration
        Route::post('/api/telegram/link-code', [\App\Http\Controllers\BrainController::class, 'generateTelegramLinkCode'])->name('api.telegram.link-code')->middleware('licensed:brain_autonomy');
        Route::post('/api/telegram/disconnect', [\App\Http\Controllers\BrainController::class, 'disconnectTelegram'])->name('api.telegram.disconnect');
        Route::post('/api/telegram/test', [\App\Http\Controllers\BrainController::class, 'testTelegramBot'])->name('api.telegram.test')->middleware('licensed:brain_autonomy');
        Route::post('/api/telegram/set-webhook', [\App\Http\Controllers\TelegramController::class, 'setWebhook'])->name('api.telegram.set-webhook')->middleware('licensed:brain_autonomy');

        // Research API
        Route::post('/api/research/test', [\App\Http\Controllers\BrainController::class, 'testResearchApi'])->name('api.research.test')->middleware('licensed:brain_autonomy');

        // Knowledge Base
        // Semantic knowledge base (GOLD) — registered before /api/knowledge/{id}
        Route::get('/api/knowledge/semantic', [\App\Http\Controllers\SemanticKnowledgeController::class, 'show'])->name('api.knowledge.semantic');
        Route::put('/api/knowledge/semantic', [\App\Http\Controllers\SemanticKnowledgeController::class, 'update'])->name('api.knowledge.semantic.update')->middleware('licensed:semantic_knowledge');
        Route::post('/api/knowledge/semantic/reindex', [\App\Http\Controllers\SemanticKnowledgeController::class, 'reindex'])->name('api.knowledge.semantic.reindex')->middleware('licensed:semantic_knowledge');
        Route::get('/api/knowledge', [\App\Http\Controllers\BrainController::class, 'knowledge'])->name('api.knowledge.index');
        Route::post('/api/knowledge', [\App\Http\Controllers\BrainController::class, 'storeKnowledge'])->name('api.knowledge.store');
        Route::put('/api/knowledge/{id}', [\App\Http\Controllers\BrainController::class, 'updateKnowledge'])->name('api.knowledge.update');
        Route::delete('/api/knowledge/{id}', [\App\Http\Controllers\BrainController::class, 'deleteKnowledge'])->name('api.knowledge.destroy');
        Route::post('/api/knowledge/bulk-delete', [\App\Http\Controllers\BrainController::class, 'bulkDeleteKnowledge'])->name('api.knowledge.bulk-delete');
        Route::post('/api/knowledge/bulk-move', [\App\Http\Controllers\BrainController::class, 'bulkMoveKnowledge'])->name('api.knowledge.bulk-move');

        // Chat API (session-authenticated, used by Index.vue)
        Route::post('/api/chat', [\App\Http\Controllers\BrainController::class, 'chat'])->name('api.chat');
        Route::post('/api/chat/stream', [\App\Http\Controllers\BrainController::class, 'chatStream'])->name('api.chat.stream');
        Route::post('/api/chat/voice', [\App\Http\Controllers\BrainController::class, 'chatVoice'])->name('api.chat.voice')->middleware('licensed:brain_autonomy');
        // Files of the chat: photos and PDFs, each only its owner's
        Route::controller(\App\Http\Controllers\BrainAttachmentController::class)->group(function () {
            Route::post('/api/attachments', 'store')->name('api.attachments.store')->middleware('throttle:30,1,brain-attachments:');
            Route::delete('/api/attachments/{id}', 'destroy')->name('api.attachments.destroy')->whereNumber('id');
            Route::get('/attachments/{id}/file', 'file')->name('attachments.file')->whereNumber('id');
            Route::get('/attachments/{id}/thumb', 'thumb')->name('attachments.thumb')->whereNumber('id');
        });

        Route::get('/api/conversations', [\App\Http\Controllers\BrainController::class, 'conversations'])->name('api.conversations');
        Route::get('/api/conversations/{id}', [\App\Http\Controllers\BrainController::class, 'conversation'])->name('api.conversations.show');
        Route::put('/api/conversations/{id}', [\App\Http\Controllers\BrainController::class, 'updateConversation'])->name('api.conversations.update');
        Route::delete('/api/conversations/{id}', [\App\Http\Controllers\BrainController::class, 'destroyConversation'])->name('api.conversations.destroy');

        // Action Plans
        Route::get('/api/plans', [\App\Http\Controllers\BrainController::class, 'plans'])->name('api.plans.index');
        Route::get('/api/plans/{id}', [\App\Http\Controllers\BrainController::class, 'plan'])->name('api.plans.show');
        Route::post('/api/plans/{id}/approve', [\App\Http\Controllers\BrainController::class, 'approvePlan'])->name('api.plans.approve');

        // Approval Center (Brain 2.0)
        Route::get('/api/approvals', [\App\Http\Controllers\BrainController::class, 'approvals'])->name('api.approvals.index');
        Route::post('/api/approvals/{id}/decide', [\App\Http\Controllers\BrainController::class, 'decideApproval'])->name('api.approvals.decide');

        // Goals
        Route::get('/api/goals', [\App\Http\Controllers\BrainController::class, 'goals'])->name('api.goals.index');
        Route::post('/api/goals', [\App\Http\Controllers\BrainController::class, 'createGoal'])->name('api.goals.store')->middleware('licensed:brain_autonomy');
        Route::patch('/api/goals/{id}', [\App\Http\Controllers\BrainController::class, 'updateGoal'])->name('api.goals.update')->middleware('licensed:brain_autonomy');
        Route::get('/api/goals/{id}/plans', [\App\Http\Controllers\BrainController::class, 'goalPlans'])->name('api.goals.plans');

        // Projects: the pages, and the JSON the public API serves too
        Route::controller(\App\Http\Controllers\BrainProjectController::class)->group(function () {
            Route::get('/projects', 'page')->name('projects.index');
            Route::get('/projects/{id}', 'show')->name('projects.show')->whereNumber('id');
            Route::get('/api/projects', 'index')->name('api.projects.index');
            Route::post('/api/projects', 'store')->name('api.projects.store');
            Route::post('/api/projects/suggest', 'suggest')->name('api.projects.suggest');
            Route::put('/api/projects/{id}', 'update')->name('api.projects.update')->whereNumber('id');
            Route::get('/api/projects/{id}/resources', 'resources')->name('api.projects.resources')->whereNumber('id');
            Route::put('/api/projects/{id}/resources', 'updateResources')->name('api.projects.resources.update')->whereNumber('id');
            Route::post('/api/projects/{id}/archive', 'archive')->name('api.projects.archive')->whereNumber('id');
            Route::delete('/api/projects/{id}', 'destroy')->name('api.projects.destroy')->whereNumber('id');
        });

        // Digest
        Route::get('/api/digest', [\App\Http\Controllers\BrainController::class, 'digest'])->name('api.digest')->middleware('licensed:brain_autonomy');
        Route::post('/api/digest/send', [\App\Http\Controllers\BrainController::class, 'sendDigest'])->name('api.digest.send')->middleware('licensed:brain_autonomy');

        // KPI
        Route::get('/api/kpi', [\App\Http\Controllers\BrainController::class, 'kpi'])->name('api.kpi');

        // Connections to outside tool servers. `brain.tools`: 404 while the switch is off, 403 for a
        // team member. The page, reading a tool list, pausing and disconnecting are open on SILVER.
        Route::prefix('tools')->name('tools.')->middleware('brain.tools')
            ->controller(\App\Http\Controllers\BrainToolsController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/connections/{connection}/tools', 'tools')->name('connections.tools')->whereNumber('connection');
                Route::delete('/connections/{connection}', 'destroy')->name('connections.destroy')->whereNumber('connection');
                Route::put('/connections/{connection}/pause', 'pause')->name('connections.pause')->whereNumber('connection');

                Route::middleware('licensed:brain_external_tools')->group(function () {
                    Route::post('/probe', 'probe')->name('probe');
                    Route::get('/oauth/callback', 'callback')->name('callback');
                    Route::post('/connections', 'store')->name('connections.store');
                    Route::post('/services/{service}/connect', 'connectService')->name('services.connect');
                    Route::post('/connections/{connection}/reconnect', 'reconnect')->name('connections.reconnect')->whereNumber('connection');
                    Route::post('/connections/{connection}/refresh', 'refresh')->name('connections.refresh')->whereNumber('connection');
                    Route::put('/connections/{connection}/tools', 'updateTools')->name('connections.tools.update')->whereNumber('connection');
                    Route::post('/connections/{connection}/tools/{tool}/try', 'try')->name('connections.tools.try')->whereNumber(['connection', 'tool']);
                });
            });

        // Brain using these tools itself. Only the panel's session gets here: no route of it is
        // under /api. Switching it back on is checked for the licence in the controller.
        Route::prefix('operator')->name('operator.')->middleware('brain.tools')
            ->controller(\App\Http\Controllers\BrainOperatorController::class)->group(function () {
                Route::get('/state', 'state')->name('state');
                Route::put('/stop', 'stop')->name('stop');
                Route::post('/tasks/{task}/stop', 'stopTask')->name('tasks.stop')->whereNumber('task');

                Route::middleware('licensed:brain_external_tools')->group(function () {
                    Route::put('/settings', 'updateSettings')->name('settings.update');
                    Route::get('/tasks/{task}', 'task')->name('tasks.show')->whereNumber('task');
                    Route::get('/calls', 'calls')->name('calls');
                    Route::get('/calls/{call}', 'call')->name('calls.show')->whereNumber('call');
                    Route::post('/calls/{call}/approve', 'approve')->name('calls.approve')->whereNumber('call');
                    Route::post('/calls/{call}/reject', 'reject')->name('calls.reject')->whereNumber('call');
                });
            });
    });

    // AutoTag Pro - Segmentation Dashboard (GOLD)
    Route::get('segmentation', [\App\Http\Controllers\SegmentationController::class, 'index'])->name('segmentation.index')->middleware('licensed:segmentation_dashboard');

    // AI Campaign Architect
    Route::prefix('campaign-architect')->name('campaign-architect.')->group(function () {
        Route::get('/', [\App\Http\Controllers\CampaignArchitectController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\CampaignArchitectController::class, 'store'])->name('store');
        Route::get('/{plan}', [\App\Http\Controllers\CampaignArchitectController::class, 'show'])->name('show');
        Route::put('/{plan}', [\App\Http\Controllers\CampaignArchitectController::class, 'update'])->name('update');
        Route::delete('/{plan}', [\App\Http\Controllers\CampaignArchitectController::class, 'destroy'])->name('destroy');
        Route::post('/{plan}/generate', [\App\Http\Controllers\CampaignArchitectController::class, 'generateStrategy'])->name('generate');
        Route::post('/{plan}/forecast', [\App\Http\Controllers\CampaignArchitectController::class, 'updateForecast'])->name('forecast');
        Route::post('/{plan}/export', [\App\Http\Controllers\CampaignArchitectController::class, 'export'])->name('export');
    });

    Route::prefix('api/campaign-architect')->name('api.campaign-architect.')->group(function () {
        Route::get('/audience', [\App\Http\Controllers\CampaignArchitectController::class, 'getAudienceData'])->name('audience');
        Route::get('/benchmarks', [\App\Http\Controllers\CampaignArchitectController::class, 'getBenchmarks'])->name('benchmarks');
    });

    // AI Campaign Auditor (GOLD): running audits and applying recommendations need the
    // licence; past audits stay readable
    Route::prefix('campaign-auditor')->name('campaign-auditor.')->group(function () {
        Route::get('/', [\App\Http\Controllers\CampaignAuditorController::class, 'index'])->name('index');
        Route::post('/run', [\App\Http\Controllers\CampaignAuditorController::class, 'runAudit'])->name('run')->middleware('licensed:campaign_auditor');
        Route::get('/{audit}', [\App\Http\Controllers\CampaignAuditorController::class, 'show'])->name('show');
        Route::get('/{audit}/issues', [\App\Http\Controllers\CampaignAuditorController::class, 'issues'])->name('issues');
        Route::post('/issues/{issue}/mark-fixed', [\App\Http\Controllers\CampaignAuditorController::class, 'markFixed'])->name('mark-fixed');

        // Recommendations
        Route::get('/{audit}/recommendations', [\App\Http\Controllers\CampaignAuditorController::class, 'recommendations'])->name('recommendations');
        Route::post('/recommendations/{recommendation}/apply', [\App\Http\Controllers\CampaignAuditorController::class, 'applyRecommendation'])->name('recommendations.apply')->middleware('licensed:campaign_auditor');
        Route::post('/recommendations/{recommendation}/measure', [\App\Http\Controllers\CampaignAuditorController::class, 'measureImpact'])->name('recommendations.measure')->middleware('licensed:campaign_auditor');

        // Advisor Settings
        Route::get('/advisor/settings', [\App\Http\Controllers\CampaignAuditorController::class, 'getAdvisorSettings'])->name('advisor.settings');
        Route::put('/advisor/settings', [\App\Http\Controllers\CampaignAuditorController::class, 'updateAdvisorSettings'])->name('advisor.settings.update')->middleware('licensed:campaign_auditor');
    });

    Route::prefix('api/campaign-auditor')->name('api.campaign-auditor.')->group(function () {
        Route::get('/dashboard-widget', [\App\Http\Controllers\CampaignAuditorController::class, 'dashboardWidget'])->name('dashboard-widget');
        Route::get('/statistics', [\App\Http\Controllers\CampaignAuditorController::class, 'statistics'])->name('statistics');
    });

    // Campaign Statistics (Tag-based Analytics)
    Route::prefix('campaign-stats')->name('campaign-stats.')->group(function () {
        Route::get('/', [\App\Http\Controllers\CampaignStatsController::class, 'index'])->name('index');
        Route::get('/{tag}', [\App\Http\Controllers\CampaignStatsController::class, 'show'])->name('show');
        Route::get('/{tag}/stats', [\App\Http\Controllers\CampaignStatsController::class, 'getTagStats'])->name('stats');
        Route::post('/{tag}/ai-analysis', [\App\Http\Controllers\CampaignStatsController::class, 'generateAiAnalysis'])->name('ai-analysis')->middleware('licensed:campaign_auditor');
        Route::get('/{tag}/export', [\App\Http\Controllers\CampaignStatsController::class, 'export'])->name('export');
    });

    // AI Integrations
    Route::prefix('settings/ai-integrations')->name('settings.ai-integrations.')->group(function () {
        Route::get('/', [\App\Http\Controllers\AiIntegrationController::class, 'index'])->name('index');
        Route::get('/providers', [\App\Http\Controllers\AiIntegrationController::class, 'providers'])->name('providers');
        Route::post('/', [\App\Http\Controllers\AiIntegrationController::class, 'store'])->name('store');
        Route::put('/{integration}', [\App\Http\Controllers\AiIntegrationController::class, 'update'])->name('update');
        Route::delete('/{integration}', [\App\Http\Controllers\AiIntegrationController::class, 'destroy'])->name('destroy');
        Route::post('/{integration}/test', [\App\Http\Controllers\AiIntegrationController::class, 'testConnection'])->name('test');
        Route::get('/{integration}/models', [\App\Http\Controllers\AiIntegrationController::class, 'fetchModels'])->name('models');
        Route::post('/{integration}/models', [\App\Http\Controllers\AiIntegrationController::class, 'addModel'])->name('models.add');
        Route::delete('/{integration}/models/{model}', [\App\Http\Controllers\AiIntegrationController::class, 'removeModel'])->name('models.remove');
    });

    // Sign-in to the ChatGPT plan. The counters have names of their own: without them the
    // questions about one code would use up the starts
    Route::prefix('settings/chatgpt-plan')->name('settings.chatgpt-plan.')->group(function () {
        Route::post('/login', [\App\Http\Controllers\ChatGptPlanController::class, 'start'])->name('login.start')->middleware('throttle:6,1,chatgpt-plan-start:');
        Route::get('/login', [\App\Http\Controllers\ChatGptPlanController::class, 'poll'])->name('login.poll')->middleware('throttle:40,1,chatgpt-plan-poll:');
        Route::delete('/login', [\App\Http\Controllers\ChatGptPlanController::class, 'cancel'])->name('login.cancel');
        Route::delete('/', [\App\Http\Controllers\ChatGptPlanController::class, 'disconnect'])->name('disconnect');
    });

    // Integrations Settings (Google OAuth, etc.)
    Route::prefix('settings/integrations')->name('settings.integrations.')->group(function () {
        Route::get('/', [\App\Http\Controllers\IntegrationSettingsController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\IntegrationSettingsController::class, 'store'])->name('store');
        Route::delete('/{integration}', [\App\Http\Controllers\IntegrationSettingsController::class, 'destroy'])->name('destroy');
        Route::get('/{integration}/verify', [\App\Http\Controllers\IntegrationSettingsController::class, 'verify'])->name('verify');
    });

    // Google Calendar Integration
    Route::prefix('settings/calendar')->name('settings.calendar.')->group(function () {
        Route::get('/', [\App\Http\Controllers\GoogleCalendarController::class, 'index'])->name('index');
        Route::get('/connect/{integration}', [\App\Http\Controllers\GoogleCalendarController::class, 'connect'])->name('connect');
        Route::get('/callback', [\App\Http\Controllers\GoogleCalendarController::class, 'callback'])->name('callback');
        Route::post('/disconnect/{connection}', [\App\Http\Controllers\GoogleCalendarController::class, 'disconnect'])->name('disconnect');
        Route::put('/settings/{connection}', [\App\Http\Controllers\GoogleCalendarController::class, 'updateSettings'])->name('settings');
        Route::post('/sync/{connection}', [\App\Http\Controllers\GoogleCalendarController::class, 'syncNow'])->name('sync');
        Route::post('/bulk-sync/{connection}', [\App\Http\Controllers\GoogleCalendarController::class, 'bulkSync'])->name('bulk-sync');
        Route::post('/refresh-channel/{connection}', [\App\Http\Controllers\GoogleCalendarController::class, 'refreshChannel'])->name('refresh-channel');
        Route::get('/status', [\App\Http\Controllers\GoogleCalendarController::class, 'syncStatus'])->name('status');
        Route::put('/task-colors/{connection}', [\App\Http\Controllers\GoogleCalendarController::class, 'updateTaskColors'])->name('task-colors');
    });

    // System Pages (HTML pages shown after actions)
    Route::prefix('settings/system-pages')->name('settings.system-pages.')->group(function () {
        Route::get('/', [\App\Http\Controllers\SystemPageController::class, 'index'])->name('index');
        Route::get('/{systemPage}/edit', [\App\Http\Controllers\SystemPageController::class, 'edit'])->name('edit');
        Route::put('/{systemPage}', [\App\Http\Controllers\SystemPageController::class, 'update'])->name('update');
        Route::delete('/{systemPage}', [\App\Http\Controllers\SystemPageController::class, 'destroy'])->name('destroy');
    });

    // System Emails (email templates)
    Route::prefix('settings/system-emails')->name('settings.system-emails.')->group(function () {
        Route::get('/', [\App\Http\Controllers\SystemEmailController::class, 'index'])->name('index');
        Route::get('/{systemEmail}/edit', [\App\Http\Controllers\SystemEmailController::class, 'edit'])->name('edit');
        Route::put('/{systemEmail}', [\App\Http\Controllers\SystemEmailController::class, 'update'])->name('update');
        Route::post('/{systemEmail}/toggle', [\App\Http\Controllers\SystemEmailController::class, 'toggle'])->name('toggle');
        Route::delete('/{systemEmail}', [\App\Http\Controllers\SystemEmailController::class, 'destroy'])->name('destroy');
    });

    // Mailboxes (Email Providers)
    Route::prefix('settings/mailboxes')->name('settings.mailboxes.')->group(function () {
        Route::get('/gmail/connect/{mailbox}', [\App\Http\Controllers\GmailOAuthController::class, 'connect'])->name('gmail.connect');
        Route::get('/gmail/callback', [\App\Http\Controllers\GmailOAuthController::class, 'callback'])->name('gmail.callback');
        Route::post('/gmail/disconnect/{mailbox}', [\App\Http\Controllers\GmailOAuthController::class, 'disconnect'])->name('gmail.disconnect');

        // CRUD routes must be after specific routes to avoid ID collisions
        Route::get('/', [\App\Http\Controllers\MailboxController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\MailboxController::class, 'store'])->name('store');
        Route::put('/{mailbox}', [\App\Http\Controllers\MailboxController::class, 'update'])->name('update');
        Route::delete('/{mailbox}', [\App\Http\Controllers\MailboxController::class, 'destroy'])->name('destroy');
        Route::post('/{mailbox}/test', [\App\Http\Controllers\MailboxController::class, 'test'])->name('test');
        Route::post('/{mailbox}/test-bounce', [\App\Http\Controllers\MailboxController::class, 'testBounce'])->name('test-bounce');
        Route::post('/{mailbox}/bounce-webhook-token', [\App\Http\Controllers\MailboxController::class, 'regenerateBounceWebhookToken'])->name('bounce-webhook-token');
        Route::post('/{mailbox}/test-reply', [\App\Http\Controllers\MailboxController::class, 'testReply'])->name('test-reply');
        Route::post('/{mailbox}/check-reputation', [\App\Http\Controllers\MailboxController::class, 'checkReputation'])->name('check-reputation');
        Route::post('/{mailbox}/default', [\App\Http\Controllers\MailboxController::class, 'setDefault'])->name('default');
    });

    // SMS Providers
    Route::prefix('settings/sms-providers')->name('settings.sms-providers.')->group(function () {
        Route::get('/', [\App\Http\Controllers\SmsProviderController::class, 'index'])->name('index');
        Route::get('/fields/{provider}', [\App\Http\Controllers\SmsProviderController::class, 'fields'])->name('fields');
        Route::post('/', [\App\Http\Controllers\SmsProviderController::class, 'store'])->name('store');
        Route::put('/{smsProvider}', [\App\Http\Controllers\SmsProviderController::class, 'update'])->name('update');
        Route::delete('/{smsProvider}', [\App\Http\Controllers\SmsProviderController::class, 'destroy'])->name('destroy');
        Route::post('/{smsProvider}/test', [\App\Http\Controllers\SmsProviderController::class, 'test'])->name('test');
        Route::post('/{smsProvider}/default', [\App\Http\Controllers\SmsProviderController::class, 'setDefault'])->name('default');
    });

    // CRON Settings
    Route::prefix('settings/cron')->name('settings.cron.')->group(function () {
        Route::get('/', [\App\Http\Controllers\CronSettingsController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\CronSettingsController::class, 'store'])->name('store');
        Route::get('/stats', [\App\Http\Controllers\CronSettingsController::class, 'stats'])->name('stats');
        Route::get('/logs', [\App\Http\Controllers\CronSettingsController::class, 'logs'])->name('logs');
        Route::get('/status', [\App\Http\Controllers\CronSettingsController::class, 'cronStatus'])->name('status');
        Route::post('/clear-logs', [\App\Http\Controllers\CronSettingsController::class, 'clearLogs'])->name('clear-logs');
        Route::post('/test', [\App\Http\Controllers\CronSettingsController::class, 'testDispatch'])->name('test');
    });

    // Custom Fields (Settings > Zarządzanie Polami)
    Route::prefix('settings/fields')->name('settings.fields.')->group(function () {
        Route::get('/', [\App\Http\Controllers\CustomFieldController::class, 'index'])->name('index');
        Route::get('/create', [\App\Http\Controllers\CustomFieldController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\CustomFieldController::class, 'store'])->name('store');
        Route::get('/{field}/edit', [\App\Http\Controllers\CustomFieldController::class, 'edit'])->name('edit');
        Route::put('/{field}', [\App\Http\Controllers\CustomFieldController::class, 'update'])->name('update');
        Route::delete('/{field}', [\App\Http\Controllers\CustomFieldController::class, 'destroy'])->name('destroy');
        Route::post('/update-order', [\App\Http\Controllers\CustomFieldController::class, 'updateOrder'])->name('update-order');
    });

    // Placeholders API
    Route::get('/api/placeholders', [\App\Http\Controllers\CustomFieldController::class, 'placeholders'])->name('api.placeholders');
    Route::get('/api/lists/{list}/fields', [\App\Http\Controllers\CustomFieldController::class, 'listFields'])->name('api.list-fields');

    // Global Defaults
    Route::get('/defaults', [\App\Http\Controllers\DefaultSettingsController::class, 'index'])->name('defaults.index');
    Route::post('/defaults', [\App\Http\Controllers\DefaultSettingsController::class, 'store'])->name('defaults.store');

    // API Keys Management
    Route::prefix('settings/api-keys')->name('settings.api-keys.')->group(function () {
        Route::get('/', [\App\Http\Controllers\ApiKeyController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\ApiKeyController::class, 'store'])->name('store');
        Route::put('/{apiKey}', [\App\Http\Controllers\ApiKeyController::class, 'update'])->name('update');
        Route::delete('/{apiKey}', [\App\Http\Controllers\ApiKeyController::class, 'destroy'])->name('destroy');
    });

    // Connector: the remote MCP endpoint (/mcp) — address, connected apps, instructions
    Route::prefix('settings/connector')->name('settings.connector.')->group(function () {
        Route::get('/', [\App\Http\Controllers\ConnectorSettingsController::class, 'index'])->name('index');
        Route::delete('/connections/{connection}', [\App\Http\Controllers\ConnectorSettingsController::class, 'destroy'])->name('connections.destroy');
    });

    // Backup Management
    Route::prefix('settings/backup')->name('settings.backup.')->group(function () {
        Route::get('/', [\App\Http\Controllers\BackupController::class, 'index'])->name('index');
        Route::post('/create', [\App\Http\Controllers\BackupController::class, 'create'])->name('create');
        Route::post('/restore/{filename}', [\App\Http\Controllers\BackupController::class, 'restore'])->name('restore');
        Route::get('/download/{filename}', [\App\Http\Controllers\BackupController::class, 'download'])->name('download');
        Route::delete('/{filename}', [\App\Http\Controllers\BackupController::class, 'destroy'])->name('destroy');
    });

    // Global Stats (Analytics)
    Route::prefix('settings/stats')->name('settings.stats.')->group(function () {
        Route::get('/', [\App\Http\Controllers\GlobalStatsController::class, 'index'])->name('index');
        Route::get('/monthly/{year}/{month}', [\App\Http\Controllers\GlobalStatsController::class, 'getMonthlyStats'])->name('monthly');
        Route::get('/export/{year}/{month}', [\App\Http\Controllers\GlobalStatsController::class, 'export'])->name('export');
    });

    // Global Search API
    Route::get('/api/search', [\App\Http\Controllers\GlobalSearchController::class, 'search'])->name('api.search');

    // Dashboard Stats API
    Route::get('/api/dashboard/stats', [\App\Http\Controllers\GlobalStatsController::class, 'getDashboardStats'])->name('api.dashboard.stats');

    // Sales: the ledger entries behind the dashboard's figures
    Route::get('/sales', [\App\Http\Controllers\SalesController::class, 'index'])->name('sales.index');
    Route::get('/sales/export', [\App\Http\Controllers\SalesController::class, 'export'])->name('sales.export');

    // Notifications API
    Route::prefix('api/notifications')->name('api.notifications.')->group(function () {
        Route::get('/', [\App\Http\Controllers\NotificationController::class, 'index'])->name('index');
        Route::get('/unread-count', [\App\Http\Controllers\NotificationController::class, 'unreadCount'])->name('unread-count');
        Route::get('/recent', [\App\Http\Controllers\NotificationController::class, 'recent'])->name('recent');
        Route::post('/{notification}/read', [\App\Http\Controllers\NotificationController::class, 'markAsRead'])->name('read');
        Route::post('/read-all', [\App\Http\Controllers\NotificationController::class, 'markAllAsRead'])->name('read-all');
        Route::delete('/{notification}', [\App\Http\Controllers\NotificationController::class, 'destroy'])->name('destroy');
    });

    // Activity Logs (Audit Log)
    Route::prefix('settings/activity-logs')->name('settings.activity-logs.')->group(function () {
        Route::get('/', [\App\Http\Controllers\ActivityLogController::class, 'index'])->name('index');
        Route::get('/export', [\App\Http\Controllers\ActivityLogController::class, 'export'])->name('export');
        Route::delete('/cleanup', [\App\Http\Controllers\ActivityLogController::class, 'cleanup'])->name('cleanup');
    });

    // System Logs (Laravel Log Viewer)
    Route::prefix('settings/logs')->name('settings.logs.')->group(function () {
        Route::get('/', [\App\Http\Controllers\LogViewerController::class, 'index'])->name('index');
        Route::get('/content', [\App\Http\Controllers\LogViewerController::class, 'getLogContent'])->name('content');
        Route::post('/clear', [\App\Http\Controllers\LogViewerController::class, 'clearLog'])->name('clear');
        Route::get('/settings', [\App\Http\Controllers\LogViewerController::class, 'getSettings'])->name('settings');
        Route::post('/settings', [\App\Http\Controllers\LogViewerController::class, 'saveSettings'])->name('settings.save');
        // Webhook logs
        Route::get('/webhooks', [\App\Http\Controllers\LogViewerController::class, 'getWebhookLogs'])->name('webhooks');
        Route::delete('/webhooks/clear', [\App\Http\Controllers\LogViewerController::class, 'clearWebhookLogs'])->name('webhooks.clear');
        // API request logs
        Route::get('/api-requests', [\App\Http\Controllers\LogViewerController::class, 'getApiLogs'])->name('api-requests');
        Route::delete('/api-requests/clear', [\App\Http\Controllers\LogViewerController::class, 'clearApiLogs'])->name('api-requests.clear');
    });

    // Tracked Links Dashboard
    Route::prefix('settings/tracked-links')->name('settings.tracked-links.')->group(function () {
        Route::get('/', [\App\Http\Controllers\TrackedLinksController::class, 'index'])->name('index');
        Route::get('/show', [\App\Http\Controllers\TrackedLinksController::class, 'show'])->name('show');
        Route::get('/export', [\App\Http\Controllers\TrackedLinksController::class, 'export'])->name('export');
    });

    // Updates/Changelog
    Route::get('/update', [\App\Http\Controllers\UpdatesController::class, 'index'])->name('update.index');

    // Marketplace (Coming Soon)
    Route::get('/marketplace', fn() => Inertia::render('Marketplace/Index'))->name('marketplace.index');
    Route::get('/marketplace/n8n', fn() => Inertia::render('Marketplace/N8n'))->name('marketplace.n8n');
    Route::get('/marketplace/stripe', fn() => Inertia::render('Marketplace/Stripe'))->name('marketplace.stripe');
    Route::get('/marketplace/woocommerce', fn() => Inertia::render('Marketplace/WooCommerce'))->name('marketplace.woocommerce');
    Route::get('/marketplace/shopify', fn() => Inertia::render('Marketplace/Shopify'))->name('marketplace.shopify');
    Route::get('/marketplace/woocommerce/download', function () {
        $path = public_path('plugins/woocommerce/netsendo-woocommerce.zip');
        if (!file_exists($path)) {
            abort(404, 'Plugin file not found');
        }
        return response()->download($path, 'netsendo-woocommerce.zip');
    })->name('marketplace.woocommerce.download');

    // WordPress Integration
    Route::get('/marketplace/wordpress', fn() => Inertia::render('Marketplace/WordPress'))->name('marketplace.wordpress');
    Route::get('/marketplace/wordpress/download', function () {
        $path = public_path('plugins/wordpress/netsendo-wordpress.zip');
        if (!file_exists($path)) {
            abort(404, 'Plugin file not found');
        }
        return response()->download($path, 'netsendo-wordpress.zip');
    })->name('marketplace.wordpress.download');

    // MCP Integration (AI Assistants)
    Route::get('/marketplace/mcp', fn() => Inertia::render('Marketplace/MCP'))->name('marketplace.mcp');

    // Services with a tool server of their own (hosting, phone assistants): connected with one button
    foreach (['aderlo-cloud', 'telofia', 'voxiora', 'gapli', 'aiagenthub-social', 'higgsfield'] as $service) {
        Route::get("/marketplace/{$service}", \App\Http\Controllers\MarketplaceToolServerController::class)
            ->defaults('service', $service)
            ->name("marketplace.{$service}");
    }

    // Gmail Integration (Email Inboxes)
    Route::get('/marketplace/gmail', fn() => Inertia::render('Marketplace/Gmail'))->name('marketplace.gmail');

    // Google Calendar Integration (CRM)
    Route::get('/marketplace/google-calendar', fn() => Inertia::render('Marketplace/GoogleCalendar'))->name('marketplace.google-calendar');

    // Google Meet Integration (CRM Video Meetings)
    Route::get('/marketplace/google-meet', fn() => Inertia::render('Marketplace/GoogleMeet'))->name('marketplace.google-meet');

    // Zoom Integration (CRM Video Meetings)
    Route::get('/marketplace/zoom', fn() => Inertia::render('Marketplace/Zoom'))->name('marketplace.zoom');

    // Zoom Settings
    Route::prefix('settings/zoom')->name('settings.zoom.')->group(function () {
        Route::get('/', [\App\Http\Controllers\ZoomController::class, 'index'])->name('index');
        Route::post('/save', [\App\Http\Controllers\ZoomController::class, 'save'])->name('save');
        Route::get('/connect', [\App\Http\Controllers\ZoomController::class, 'connect'])->name('connect');
        Route::get('/callback', [\App\Http\Controllers\ZoomController::class, 'callback'])->name('callback');
        Route::post('/disconnect', [\App\Http\Controllers\ZoomController::class, 'disconnect'])->name('disconnect');
        Route::get('/status', [\App\Http\Controllers\ZoomController::class, 'status'])->name('status');
    });

    // MCP Status API
    Route::prefix('mcp')->name('mcp.')->group(function () {
        Route::get('/status', [\App\Http\Controllers\McpStatusController::class, 'status'])->name('status');
        Route::post('/test', [\App\Http\Controllers\McpStatusController::class, 'test'])->name('test');
    });

    // Calendly Integration
    Route::prefix('settings/calendly')->name('settings.calendly.')->group(function () {
        Route::get('/', [\App\Http\Controllers\CalendlyController::class, 'index'])->name('index');
        Route::post('/connect', [\App\Http\Controllers\CalendlyController::class, 'connect'])->name('connect');
        Route::get('/callback', [\App\Http\Controllers\CalendlyController::class, 'callback'])->name('callback');
        Route::post('/{integration}/disconnect', [\App\Http\Controllers\CalendlyController::class, 'disconnect'])->name('disconnect');
        Route::put('/{integration}/settings', [\App\Http\Controllers\CalendlyController::class, 'updateSettings'])->name('settings');
        Route::post('/{integration}/sync-event-types', [\App\Http\Controllers\CalendlyController::class, 'syncEventTypes'])->name('sync-event-types');
        Route::post('/{integration}/test-webhook', [\App\Http\Controllers\CalendlyController::class, 'testWebhook'])->name('test-webhook');
        Route::get('/{integration}/events', [\App\Http\Controllers\CalendlyController::class, 'events'])->name('events');
    });

    // Calendly Marketplace
    Route::get('/marketplace/calendly', fn() => Inertia::render('Marketplace/Calendly'))->name('marketplace.calendly');
    Route::get('/marketplace/telegram', fn() => Inertia::render('Marketplace/Telegram'))->name('marketplace.telegram');

    // Brain Research Integrations
    Route::get('/marketplace/perplexity', fn() => Inertia::render('Marketplace/Perplexity'))->name('marketplace.perplexity');
    Route::get('/marketplace/serpapi', fn() => Inertia::render('Marketplace/SerpAPI'))->name('marketplace.serpapi');

    // Stripe Settings
    Route::prefix('settings/stripe')->name('settings.stripe.')->group(function () {
        Route::get('/', [\App\Http\Controllers\StripeSettingsController::class, 'index'])->name('index');
        Route::post('/platform', [\App\Http\Controllers\StripeSettingsController::class, 'updatePlatform'])->name('platform.update');

        Route::post('/connections', [\App\Http\Controllers\StripeConnectionController::class, 'store'])->name('connections.store');
        Route::put('/connections/{connection}', [\App\Http\Controllers\StripeConnectionController::class, 'update'])->name('connections.update');
        Route::post('/connections/{connection}/owner', [\App\Http\Controllers\StripeConnectionController::class, 'owner'])->name('connections.owner');
        Route::post('/connections/{connection}/test', [\App\Http\Controllers\StripeConnectionController::class, 'test'])->name('connections.test');
        Route::post('/connections/{connection}/events-setup', [\App\Http\Controllers\StripeConnectionController::class, 'eventsSetup'])->name('connections.events-setup');
        Route::post('/connections/{connection}/history', [\App\Http\Controllers\StripeConnectionController::class, 'history'])->name('connections.history');
        Route::get('/connections/{connection}/events', [\App\Http\Controllers\StripeConnectionController::class, 'events'])->name('connections.events');
        Route::post('/connections/{connection}/reconcile', [\App\Http\Controllers\StripeConnectionController::class, 'reconcile'])->name('connections.reconcile');
        Route::delete('/connections/{connection}', [\App\Http\Controllers\StripeConnectionController::class, 'destroy'])->name('connections.destroy');

        // Sign in with Stripe
        Route::get('/oauth/authorize', [\App\Http\Controllers\StripeOAuthController::class, 'redirectToStripe'])->name('oauth.authorize');
        Route::get('/oauth/callback', [\App\Http\Controllers\StripeOAuthController::class, 'callback'])->name('oauth.callback');
    });

    // Stripe Products (Settings)
    Route::prefix('settings/stripe-products')->name('settings.stripe-products.')->group(function () {
        Route::get('/', [\App\Http\Controllers\StripeProductController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\StripeProductController::class, 'store'])->name('store');
        Route::get('/catalogue', [\App\Http\Controllers\StripeProductController::class, 'catalogue'])->name('catalogue');
        Route::post('/sync', [\App\Http\Controllers\StripeProductController::class, 'sync'])->name('sync');
        Route::put('/{product}', [\App\Http\Controllers\StripeProductController::class, 'update'])->name('update');
        Route::delete('/{product}', [\App\Http\Controllers\StripeProductController::class, 'destroy'])->name('destroy');
        Route::get('/{product}/transactions', [\App\Http\Controllers\StripeProductController::class, 'transactions'])->name('transactions');
        Route::post('/{product}/checkout-url', [\App\Http\Controllers\StripeProductController::class, 'checkoutUrl'])->name('checkout-url');
        Route::get('/all-transactions', [\App\Http\Controllers\StripeProductController::class, 'allTransactions'])->name('all-transactions');
    });

    // Polar Marketplace Page
    Route::get('/marketplace/polar', fn() => Inertia::render('Marketplace/Polar'))->name('marketplace.polar');

    // Polar Settings
    Route::prefix('settings/polar')->name('settings.polar.')->group(function () {
        Route::get('/', [\App\Http\Controllers\PolarSettingsController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\PolarSettingsController::class, 'update'])->name('update');
        Route::post('/test-connection', [\App\Http\Controllers\PolarSettingsController::class, 'testConnection'])->name('test-connection');
    });

    // Pixel Settings
    Route::prefix('settings/pixel')->name('settings.pixel.')->group(function () {
        Route::get('/', [\App\Http\Controllers\PixelSettingsController::class, 'index'])->name('index');
        Route::get('/stats', [\App\Http\Controllers\PixelSettingsController::class, 'stats'])->name('stats');
        Route::get('/live-visitors', [\App\Http\Controllers\PixelSettingsController::class, 'liveVisitors'])->name('live-visitors');
    });

    // WooCommerce Integration Settings
    Route::prefix('settings/woocommerce')->name('settings.woocommerce.')->group(function () {
        Route::get('/', [\App\Http\Controllers\WooCommerceIntegrationController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\WooCommerceIntegrationController::class, 'store'])->name('store');
        Route::put('/{id}', [\App\Http\Controllers\WooCommerceIntegrationController::class, 'update'])->name('update');
        Route::delete('/{id}', [\App\Http\Controllers\WooCommerceIntegrationController::class, 'destroy'])->name('destroy');
        Route::post('/test', [\App\Http\Controllers\WooCommerceIntegrationController::class, 'testConnection'])->name('test');
        Route::post('/{id}/disconnect', [\App\Http\Controllers\WooCommerceIntegrationController::class, 'disconnect'])->name('disconnect');
        Route::post('/{id}/reconnect', [\App\Http\Controllers\WooCommerceIntegrationController::class, 'reconnect'])->name('reconnect');
        Route::post('/{id}/set-default', [\App\Http\Controllers\WooCommerceIntegrationController::class, 'setDefault'])->name('set-default');
    });

    // Template Products API (WooCommerce + Pixel)
    Route::prefix('api/templates/products')->name('api.templates.products.')->group(function () {
        Route::get('/woocommerce', [\App\Http\Controllers\TemplateProductsController::class, 'woocommerceProducts'])->name('woocommerce');
        Route::get('/woocommerce/categories', [\App\Http\Controllers\TemplateProductsController::class, 'woocommerceCategories'])->name('woocommerce.categories');
        Route::get('/woocommerce/{productId}/variations', [\App\Http\Controllers\TemplateProductsController::class, 'getProductVariations'])->name('woocommerce.variations');
        Route::get('/woocommerce/{productId}', [\App\Http\Controllers\TemplateProductsController::class, 'getProduct'])->name('woocommerce.get');
        Route::get('/recently-viewed', [\App\Http\Controllers\TemplateProductsController::class, 'recentlyViewed'])->name('recently-viewed');
        Route::get('/connection-status', [\App\Http\Controllers\TemplateProductsController::class, 'connectionStatus'])->name('connection-status');
    });

    // Polar Products (Settings)
    Route::prefix('settings/polar-products')->name('settings.polar-products.')->group(function () {
        Route::get('/', [\App\Http\Controllers\PolarProductController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\PolarProductController::class, 'store'])->name('store');
        Route::post('/sync', [\App\Http\Controllers\PolarProductController::class, 'sync'])->name('sync');
        Route::put('/{product}', [\App\Http\Controllers\PolarProductController::class, 'update'])->name('update');
        Route::delete('/{product}', [\App\Http\Controllers\PolarProductController::class, 'destroy'])->name('destroy');
        Route::get('/{product}/transactions', [\App\Http\Controllers\PolarProductController::class, 'transactions'])->name('transactions');
        Route::post('/{product}/checkout-url', [\App\Http\Controllers\PolarProductController::class, 'checkoutUrl'])->name('checkout-url');
        Route::get('/all-transactions', [\App\Http\Controllers\PolarProductController::class, 'allTransactions'])->name('all-transactions');
    });

    // Tpay Marketplace Page
    Route::get('/marketplace/tpay', fn() => Inertia::render('Marketplace/Tpay'))->name('marketplace.tpay');

    // Tpay Settings
    // Opt-in, anonymous usage report (administrator only, docs/TELEMETRY.md)
    Route::prefix('settings/telemetry')->name('settings.telemetry.')->group(function () {
        Route::get('/', [\App\Http\Controllers\TelemetrySettingsController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\TelemetrySettingsController::class, 'update'])->name('update');
        Route::post('/dismiss', [\App\Http\Controllers\TelemetrySettingsController::class, 'dismiss'])->name('dismiss');
    });

    Route::prefix('settings/tpay')->name('settings.tpay.')->group(function () {
        Route::get('/', [\App\Http\Controllers\TpaySettingsController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\TpaySettingsController::class, 'update'])->name('update');
        Route::post('/test-connection', [\App\Http\Controllers\TpaySettingsController::class, 'testConnection'])->name('test-connection');
    });

    // Tpay Products (Settings)
    Route::prefix('settings/tpay-products')->name('settings.tpay-products.')->group(function () {
        Route::get('/', [\App\Http\Controllers\TpayProductController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\TpayProductController::class, 'store'])->name('store');
        Route::put('/{product}', [\App\Http\Controllers\TpayProductController::class, 'update'])->name('update');
        Route::delete('/{product}', [\App\Http\Controllers\TpayProductController::class, 'destroy'])->name('destroy');
        Route::get('/{product}/transactions', [\App\Http\Controllers\TpayProductController::class, 'transactions'])->name('transactions');
        Route::post('/{product}/checkout-url', [\App\Http\Controllers\TpayProductController::class, 'checkoutUrl'])->name('checkout-url');
        Route::get('/all-transactions', [\App\Http\Controllers\TpayProductController::class, 'allTransactions'])->name('all-transactions');
    });

    // Sales Funnels (for external page product embedding)
    Route::prefix('settings/sales-funnels')->name('settings.sales-funnels.')->group(function () {
        Route::get('/', [\App\Http\Controllers\SalesFunnelController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\SalesFunnelController::class, 'store'])->name('store');
        Route::put('/{salesFunnel}', [\App\Http\Controllers\SalesFunnelController::class, 'update'])->name('update');
        Route::delete('/{salesFunnel}', [\App\Http\Controllers\SalesFunnelController::class, 'destroy'])->name('destroy');
        Route::get('/options', [\App\Http\Controllers\SalesFunnelController::class, 'getOptions'])->name('options');
        Route::post('/embed-code', [\App\Http\Controllers\SalesFunnelController::class, 'getEmbedCode'])->name('embed-code');
        Route::post('/assign', [\App\Http\Controllers\SalesFunnelController::class, 'assign'])->name('assign');
    });

    // Name Database (Gender Personalization)
    Route::prefix('settings/names')->name('settings.names.')->group(function () {
        Route::get('/', [\App\Http\Controllers\NameDatabaseController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\NameDatabaseController::class, 'store'])->name('store');
        Route::put('/{name}', [\App\Http\Controllers\NameDatabaseController::class, 'update'])->name('update');
        Route::delete('/{name}', [\App\Http\Controllers\NameDatabaseController::class, 'destroy'])->name('destroy');
        Route::post('/import', [\App\Http\Controllers\NameDatabaseController::class, 'import'])->name('import');
        Route::get('/export', [\App\Http\Controllers\NameDatabaseController::class, 'export'])->name('export');

        // Gender matching API
        Route::get('/gender-matching/stats', [\App\Http\Controllers\NameDatabaseController::class, 'genderMatchingStats'])->name('gender-matching.stats');
        Route::post('/gender-matching/run', [\App\Http\Controllers\NameDatabaseController::class, 'matchGenders'])->name('gender-matching.run');
        Route::get('/gender-matching/progress', [\App\Http\Controllers\NameDatabaseController::class, 'matchGendersProgress'])->name('gender-matching.progress');
        Route::post('/gender-matching/clear', [\App\Http\Controllers\NameDatabaseController::class, 'clearMatchGendersProgress'])->name('gender-matching.clear');
    });

    // User Management (Team Members)
    Route::prefix('settings/users')->name('settings.users.')->group(function () {
        Route::get('/', [\App\Http\Controllers\UserManagementController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\UserManagementController::class, 'store'])->name('store');
        Route::post('/create-user', [\App\Http\Controllers\UserManagementController::class, 'createUser'])->name('create-user');
        Route::put('/{user}/permissions', [\App\Http\Controllers\UserManagementController::class, 'updatePermissions'])->name('permissions');
        Route::delete('/{user}', [\App\Http\Controllers\UserManagementController::class, 'destroy'])->name('destroy');
        Route::delete('/invitation/{invitation}', [\App\Http\Controllers\UserManagementController::class, 'cancelInvitation'])->name('cancel-invitation');
    });
    // Webinars
    Route::prefix('webinars')->name('webinars.')->group(function () {
        Route::get('/', [\App\Http\Controllers\WebinarController::class, 'index'])->name('index');
        Route::get('/create', [\App\Http\Controllers\WebinarController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\WebinarController::class, 'store'])->name('store');
        Route::get('/{webinar}', [\App\Http\Controllers\WebinarController::class, 'show'])->name('show');
        Route::get('/{webinar}/edit', [\App\Http\Controllers\WebinarController::class, 'edit'])->name('edit');
        Route::put('/{webinar}', [\App\Http\Controllers\WebinarController::class, 'update'])->name('update');
        Route::delete('/{webinar}', [\App\Http\Controllers\WebinarController::class, 'destroy'])->name('destroy');
        Route::post('/{webinar}/duplicate', [\App\Http\Controllers\WebinarController::class, 'duplicate'])->name('duplicate');
        Route::get('/{webinar}/studio', [\App\Http\Controllers\WebinarController::class, 'studio'])->name('studio');
        Route::post('/{webinar}/start', [\App\Http\Controllers\WebinarController::class, 'start'])->name('start');
        Route::post('/{webinar}/end', [\App\Http\Controllers\WebinarController::class, 'end'])->name('end');
        Route::get('/{webinar}/analytics', [\App\Http\Controllers\WebinarController::class, 'analytics'])->name('analytics');
        Route::post('/{webinar}/update-status', [\App\Http\Controllers\WebinarController::class, 'updateStatus'])->name('update-status');

        // Chat API
        Route::get('/{webinar}/chat', [\App\Http\Controllers\WebinarChatController::class, 'index'])->name('chat.index');
        Route::post('/{webinar}/chat', [\App\Http\Controllers\WebinarChatController::class, 'send'])->name('chat.send');
        Route::post('/{webinar}/chat/{message}/pin', [\App\Http\Controllers\WebinarChatController::class, 'pin'])->name('chat.pin');
        Route::post('/{webinar}/chat/{message}/unpin', [\App\Http\Controllers\WebinarChatController::class, 'unpin'])->name('chat.unpin');
        Route::delete('/{webinar}/chat/{message}', [\App\Http\Controllers\WebinarChatController::class, 'delete'])->name('chat.delete');
        Route::post('/{webinar}/chat/{message}/highlight', [\App\Http\Controllers\WebinarChatController::class, 'highlight'])->name('chat.highlight');
        Route::get('/{webinar}/chat/questions', [\App\Http\Controllers\WebinarChatController::class, 'questions'])->name('chat.questions');
        Route::post('/{webinar}/chat/{question}/answer', [\App\Http\Controllers\WebinarChatController::class, 'answer'])->name('chat.answer');
        Route::get('/{webinar}/chat/pending', [\App\Http\Controllers\WebinarChatController::class, 'pending'])->name('chat.pending');
        Route::post('/{webinar}/chat/{message}/approve', [\App\Http\Controllers\WebinarChatController::class, 'approve'])->name('chat.approve');

        // Products
        Route::get('/{webinar}/products', [\App\Http\Controllers\WebinarProductController::class, 'index'])->name('products.index');
        Route::post('/{webinar}/products', [\App\Http\Controllers\WebinarProductController::class, 'store'])->name('products.store');
        Route::put('/{webinar}/products/{product}', [\App\Http\Controllers\WebinarProductController::class, 'update'])->name('products.update');
        Route::delete('/{webinar}/products/{product}', [\App\Http\Controllers\WebinarProductController::class, 'destroy'])->name('products.destroy');
        Route::post('/{webinar}/products/{product}/pin', [\App\Http\Controllers\WebinarProductController::class, 'pin'])->name('products.pin');
        Route::post('/{webinar}/products/{product}/unpin', [\App\Http\Controllers\WebinarProductController::class, 'unpin'])->name('products.unpin');
        Route::post('/{webinar}/products/reorder', [\App\Http\Controllers\WebinarProductController::class, 'reorder'])->name('products.reorder');

        // Auto-Webinar Configuration (GOLD): changing the schedule and chat needs the licence;
        // the configuration stays readable after a GOLD ends
        Route::get('/{webinar}/auto-config', [\App\Http\Controllers\AutoWebinarController::class, 'config'])->name('auto.config');
        Route::post('/{webinar}/auto-config/schedule', [\App\Http\Controllers\AutoWebinarController::class, 'saveSchedule'])->name('auto.schedule')->middleware('licensed:auto_webinars');
        Route::post('/{webinar}/auto-config/import-chat', [\App\Http\Controllers\AutoWebinarController::class, 'importChat'])->name('auto.import-chat')->middleware('licensed:auto_webinars');
        Route::post('/{webinar}/auto-config/generate-chat', [\App\Http\Controllers\AutoWebinarController::class, 'generateChat'])->name('auto.generate-chat')->middleware('licensed:auto_webinars');
        Route::delete('/{webinar}/auto-config/chat', [\App\Http\Controllers\AutoWebinarController::class, 'clearChat'])->name('auto.clear-chat');
        Route::get('/{webinar}/auto-config/timeline', [\App\Http\Controllers\AutoWebinarController::class, 'previewTimeline'])->name('auto.timeline');
        Route::get('/{webinar}/auto-config/sessions', [\App\Http\Controllers\AutoWebinarController::class, 'getNextSessions'])->name('auto.sessions');
        Route::post('/{webinar}/auto-config/convert', [\App\Http\Controllers\AutoWebinarController::class, 'convert'])->name('auto.convert')->middleware('licensed:auto_webinars');

        // Chat Reactions API
        Route::post('/{webinar}/reactions', [\App\Http\Controllers\WebinarChatController::class, 'addReaction'])->name('reactions.add');
        Route::get('/{webinar}/reactions/stats', [\App\Http\Controllers\WebinarChatController::class, 'reactionStats'])->name('reactions.stats');
        Route::post('/{webinar}/chat/{message}/like', [\App\Http\Controllers\WebinarChatController::class, 'like'])->name('chat.like');

        // Host Control Panel API
        Route::get('/{webinar}/host/dashboard', [\App\Http\Controllers\WebinarHostController::class, 'dashboard'])->name('host.dashboard');
        Route::post('/{webinar}/host/chat-settings', [\App\Http\Controllers\WebinarHostController::class, 'updateChatSettings'])->name('host.chat-settings');
        Route::post('/{webinar}/host/announcement', [\App\Http\Controllers\WebinarHostController::class, 'sendAnnouncement'])->name('host.announcement');
        Route::post('/{webinar}/host/trigger-product', [\App\Http\Controllers\WebinarHostController::class, 'triggerProduct'])->name('host.trigger-product');
        Route::get('/{webinar}/host/viewers', [\App\Http\Controllers\WebinarHostController::class, 'viewersCount'])->name('host.viewers');
        Route::post('/{webinar}/host/bulk-approve', [\App\Http\Controllers\WebinarHostController::class, 'bulkApprove'])->name('host.bulk-approve');
        Route::post('/{webinar}/host/bulk-delete', [\App\Http\Controllers\WebinarHostController::class, 'bulkDelete'])->name('host.bulk-delete');

        // Scenario Builder API (GOLD, routes below the page builder): adding, editing and
        // generating chat scripts needs the licence; viewing and deleting stay open
        // Funnel page builder (registration / thank-you / waiting room / replay)
        Route::get('/{webinar}/pages/{page}', [\App\Http\Controllers\WebinarPageBuilderController::class, 'edit'])->name('pages.edit');
        Route::put('/{webinar}/pages/{page}', [\App\Http\Controllers\WebinarPageBuilderController::class, 'update'])->name('pages.update');
        Route::delete('/{webinar}/pages/{page}', [\App\Http\Controllers\WebinarPageBuilderController::class, 'destroy'])->name('pages.destroy');
        Route::post('/{webinar}/pages/{page}/preset', [\App\Http\Controllers\WebinarPageBuilderController::class, 'preset'])->name('pages.preset');
        Route::post('/{webinar}/pages/{page}/preview', [\App\Http\Controllers\WebinarPageBuilderController::class, 'preview'])->name('pages.preview');

        Route::get('/{webinar}/scripts', [\App\Http\Controllers\AutoWebinarScriptController::class, 'index'])->name('scripts.index');
        Route::get('/{webinar}/scripts/builder', [\App\Http\Controllers\AutoWebinarScriptController::class, 'builder'])->name('scripts.builder');
        Route::post('/{webinar}/scripts', [\App\Http\Controllers\AutoWebinarScriptController::class, 'store'])->name('scripts.store')->middleware('licensed:auto_webinars');
        Route::put('/{webinar}/scripts/{script}', [\App\Http\Controllers\AutoWebinarScriptController::class, 'update'])->name('scripts.update')->middleware('licensed:auto_webinars');
        Route::post('/{webinar}/scripts/generate', [\App\Http\Controllers\AutoWebinarScriptController::class, 'generateRandom'])->name('scripts.generate')->middleware('licensed:auto_webinars');
        Route::delete('/{webinar}/scripts/clear', [\App\Http\Controllers\AutoWebinarScriptController::class, 'clear'])->name('scripts.clear');
        Route::delete('/{webinar}/scripts/{script}', [\App\Http\Controllers\AutoWebinarScriptController::class, 'destroy'])->name('scripts.destroy');
    });

    // A/B Testing (GOLD): creating, editing and starting tests needs the licence; reading
    // results, pausing, picking the winner and deleting stay open after a GOLD ends
    Route::prefix('ab-tests')->name('ab-tests.')->group(function () {
        Route::get('/', [\App\Http\Controllers\AbTestController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\AbTestController::class, 'store'])->name('store')->middleware('licensed:ab_tests');
        Route::get('/{abTest}', [\App\Http\Controllers\AbTestController::class, 'show'])->name('show');
        Route::put('/{abTest}', [\App\Http\Controllers\AbTestController::class, 'update'])->name('update')->middleware('licensed:ab_tests');
        Route::delete('/{abTest}', [\App\Http\Controllers\AbTestController::class, 'destroy'])->name('destroy');
        Route::post('/{abTest}/start', [\App\Http\Controllers\AbTestController::class, 'start'])->name('start')->middleware('licensed:ab_tests');
        Route::post('/{abTest}/pause', [\App\Http\Controllers\AbTestController::class, 'pause'])->name('pause');
        Route::post('/{abTest}/resume', [\App\Http\Controllers\AbTestController::class, 'resume'])->name('resume')->middleware('licensed:ab_tests');
        Route::post('/{abTest}/select-winner', [\App\Http\Controllers\AbTestController::class, 'selectWinner'])->name('select-winner');
        Route::get('/{abTest}/results', [\App\Http\Controllers\AbTestController::class, 'getResults'])->name('results');
        Route::post('/{abTest}/variants', [\App\Http\Controllers\AbTestController::class, 'addVariant'])->name('variants.add')->middleware('licensed:ab_tests');
        Route::put('/{abTest}/variants/{variant}', [\App\Http\Controllers\AbTestController::class, 'updateVariant'])->name('variants.update')->middleware('licensed:ab_tests');
        Route::delete('/{abTest}/variants/{variant}', [\App\Http\Controllers\AbTestController::class, 'deleteVariant'])->name('variants.delete');
    });

    // A/B Testing API
    Route::get('/api/messages/{message}/recommended-sample-size', [\App\Http\Controllers\AbTestController::class, 'getRecommendedSampleSize'])->name('api.ab-tests.sample-size');

    // ==================== MEDIA LIBRARY ====================

    // Media Library
    Route::prefix('media')->name('media.')->group(function () {
        Route::get('/', [\App\Http\Controllers\MediaController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\MediaController::class, 'store'])->name('store');
        Route::post('/bulk', [\App\Http\Controllers\MediaController::class, 'bulkStore'])->name('bulk-store');
        Route::get('/search', [\App\Http\Controllers\MediaController::class, 'search'])->name('search');
        Route::get('/{media}', [\App\Http\Controllers\MediaController::class, 'show'])->name('show');
        Route::put('/{media}', [\App\Http\Controllers\MediaController::class, 'update'])->name('update');
        Route::delete('/{media}', [\App\Http\Controllers\MediaController::class, 'destroy'])->name('destroy');
        Route::post('/bulk-delete', [\App\Http\Controllers\MediaController::class, 'bulkDestroy'])->name('bulk-destroy');
        Route::post('/{media}/move', [\App\Http\Controllers\MediaController::class, 'move'])->name('move');
        Route::get('/{media}/colors', [\App\Http\Controllers\MediaController::class, 'colors'])->name('colors');
    });

    // Media Folders
    Route::resource('media-folders', \App\Http\Controllers\MediaFolderController::class)->except(['show', 'create', 'edit']);

    // Brand Management
    Route::prefix('brands')->name('brands.')->group(function () {
        Route::get('/', [\App\Http\Controllers\BrandController::class, 'index'])->name('index');
        Route::get('/create', [\App\Http\Controllers\BrandController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\BrandController::class, 'store'])->name('store');
        Route::get('/{brand}', [\App\Http\Controllers\BrandController::class, 'show'])->name('show');
        Route::get('/{brand}/edit', [\App\Http\Controllers\BrandController::class, 'edit'])->name('edit');
        Route::put('/{brand}', [\App\Http\Controllers\BrandController::class, 'update'])->name('update');
        Route::delete('/{brand}', [\App\Http\Controllers\BrandController::class, 'destroy'])->name('destroy');

        // Brand Palettes
        Route::post('/{brand}/palettes', [\App\Http\Controllers\BrandController::class, 'storePalette'])->name('palettes.store');
        Route::put('/{brand}/palettes/{palette}', [\App\Http\Controllers\BrandController::class, 'updatePalette'])->name('palettes.update');
        Route::delete('/{brand}/palettes/{palette}', [\App\Http\Controllers\BrandController::class, 'destroyPalette'])->name('palettes.destroy');
        Route::get('/{brand}/colors', [\App\Http\Controllers\BrandController::class, 'allColors'])->name('colors');
        Route::post('/{brand}/extract-colors', [\App\Http\Controllers\BrandController::class, 'extractLogoColors'])->name('extract-colors');
    });

    // Media Library API for WYSIWYG
    Route::prefix('api/media')->name('api.media.')->group(function () {
        Route::get('/browse', [\App\Http\Controllers\MediaController::class, 'search'])->name('browse');
        Route::get('/colors', [\App\Http\Controllers\MediaController::class, 'allUserColors'])->name('colors');
    });

    // ==================== DELIVERABILITY SHIELD (GOLD) ====================
    // Without GOLD the dashboard shows the offer; domains and simulations stay readable and
    // removable, everything that checks, generates or simulates needs the licence

    // Deliverability Shield - DMARC Wiz & InboxPassport AI
    Route::prefix('deliverability')->name('deliverability.')->group(function () {
        // Dashboard
        Route::get('/', [\App\Http\Controllers\DeliverabilityController::class, 'index'])->name('index');

        // DMARC Wiz - Domain Management
        Route::get('/domains/add', [\App\Http\Controllers\DeliverabilityController::class, 'createDomain'])->name('domains.create')->middleware('licensed:deliverability_shield');
        Route::post('/domains', [\App\Http\Controllers\DeliverabilityController::class, 'addDomain'])->name('domains.store')->middleware('licensed:deliverability_shield');
        Route::get('/domains/{domain}', [\App\Http\Controllers\DeliverabilityController::class, 'showDomain'])->name('domains.show');
        Route::post('/domains/{domain}/verify', [\App\Http\Controllers\DeliverabilityController::class, 'verifyCname'])->name('domains.verify')->middleware('licensed:deliverability_shield');
        Route::post('/domains/{domain}/refresh', [\App\Http\Controllers\DeliverabilityController::class, 'refreshStatus'])->name('domains.refresh')->middleware('licensed:deliverability_shield');
        Route::post('/domains/{domain}/alerts', [\App\Http\Controllers\DeliverabilityController::class, 'toggleAlerts'])->name('domains.alerts')->middleware('licensed:deliverability_shield');
        Route::put('/domains/{domain}/dkim-selector', [\App\Http\Controllers\DeliverabilityController::class, 'updateDkimSelector'])->name('domains.dkim-selector')->middleware('licensed:deliverability_shield');
        Route::delete('/domains/{domain}', [\App\Http\Controllers\DeliverabilityController::class, 'removeDomain'])->name('domains.destroy');

        // DNS Record Generators (One-Click Fix)
        Route::get('/domains/{domain}/dmarc-generator', [\App\Http\Controllers\DeliverabilityController::class, 'getDmarcGenerator'])->name('domains.dmarc-generator')->middleware('licensed:deliverability_shield');
        Route::get('/domains/{domain}/spf-generator', [\App\Http\Controllers\DeliverabilityController::class, 'getSpfGenerator'])->name('domains.spf-generator')->middleware('licensed:deliverability_shield');
        Route::get('/domains/{domain}/dns-generators', [\App\Http\Controllers\DeliverabilityController::class, 'getDnsGenerators'])->name('domains.dns-generators')->middleware('licensed:deliverability_shield');

        // InboxPassport AI - Simulation
        Route::get('/inbox-passport', [\App\Http\Controllers\DeliverabilityController::class, 'showSimulator'])->name('simulator')->middleware('licensed:deliverability_shield');
        Route::post('/inbox-passport/simulate', [\App\Http\Controllers\DeliverabilityController::class, 'simulateInbox'])->name('simulate')->middleware('licensed:deliverability_shield');
        Route::post('/inbox-passport/quick-simulate', [\App\Http\Controllers\DeliverabilityController::class, 'quickSimulateInbox'])->name('quick-simulate')->middleware('licensed:deliverability_shield');
        Route::get('/simulations', [\App\Http\Controllers\DeliverabilityController::class, 'simulationHistory'])->name('simulations.index');
        Route::get('/simulations/{simulation}', [\App\Http\Controllers\DeliverabilityController::class, 'showSimulation'])->name('simulations.show');
    });

    // ==================== NETSENDO MAIL INFRASTRUCTURE (NMI, GOLD) ====================
    // Without GOLD the setup stays readable and removable and sending through it continues;
    // adding pools and IPs, provisioning, warming, DKIM and blacklist checks need the licence

    // NetSendo Mail Infrastructure - IP Pool & Dedicated IP Management
    Route::prefix('settings/nmi')->name('settings.nmi.')->group(function () {
        // Dashboard
        Route::get('/', [\App\Http\Controllers\NmiController::class, 'dashboard'])->name('dashboard');

        // IP Pools
        Route::get('/pools', [\App\Http\Controllers\NmiController::class, 'listPools'])->name('pools.index');
        Route::post('/pools', [\App\Http\Controllers\NmiController::class, 'createPool'])->name('pools.store')->middleware('licensed:mail_infrastructure');
        Route::get('/pools/{pool}', [\App\Http\Controllers\NmiController::class, 'getPool'])->name('pools.show');
        Route::delete('/pools/{pool}', [\App\Http\Controllers\NmiController::class, 'deletePool'])->name('pools.destroy');

        // Dedicated IPs
        Route::get('/ips/{ip}', [\App\Http\Controllers\NmiController::class, 'getIp'])->name('ips.show');
        Route::post('/ips/{ip}/warming/start', [\App\Http\Controllers\NmiController::class, 'startWarming'])->name('ips.warming.start')->middleware('licensed:mail_infrastructure');
        Route::post('/ips/{ip}/dkim/generate', [\App\Http\Controllers\NmiController::class, 'generateDkim'])->name('ips.dkim.generate')->middleware('licensed:mail_infrastructure');
        Route::get('/ips/{ip}/dkim/verify', [\App\Http\Controllers\NmiController::class, 'verifyDkim'])->name('ips.dkim.verify');
        Route::post('/ips/{ip}/blacklist/check', [\App\Http\Controllers\NmiController::class, 'checkBlacklist'])->name('ips.blacklist.check')->middleware('licensed:mail_infrastructure');
        Route::delete('/ips/{ip}', [\App\Http\Controllers\NmiController::class, 'deleteIp'])->name('ips.destroy');
        // Reverse DNS (PTR) of an address: look it up; set it at the provider it was ordered from
        Route::post('/ips/{ip}/ptr/check', [\App\Http\Controllers\NmiController::class, 'checkPtr'])->name('ips.ptr.check');
        Route::post('/ips/{ip}/ptr/set', [\App\Http\Controllers\NmiController::class, 'setPtr'])->name('ips.ptr.set')->middleware('licensed:mail_infrastructure');

        // Add IP to Pool
        Route::post('/pools/{pool}/ips', [\App\Http\Controllers\NmiController::class, 'addIpToPool'])->name('pools.ips.store')->middleware('licensed:mail_infrastructure');

        // MTA Status
        Route::get('/mta/status', [\App\Http\Controllers\NmiController::class, 'getMtaStatus'])->name('mta.status');

        // DKIM key of a sending domain (signs the mail of its NMI mailboxes)
        Route::get('/domains/{domain}/dkim', [\App\Http\Controllers\NmiController::class, 'getDomainDkim'])->name('domains.dkim.show');
        Route::post('/domains/{domain}/dkim/generate', [\App\Http\Controllers\NmiController::class, 'generateDomainDkim'])->name('domains.dkim.generate')->middleware('licensed:mail_infrastructure');
        Route::post('/domains/{domain}/dkim/verify', [\App\Http\Controllers\NmiController::class, 'verifyDomainDkim'])->name('domains.dkim.verify');

        // IP Providers
        Route::get('/providers', [\App\Http\Controllers\NmiController::class, 'getProviderSettings'])->name('providers.index');
        Route::post('/providers', [\App\Http\Controllers\NmiController::class, 'saveProviderSettings'])->name('providers.store')->middleware('licensed:mail_infrastructure');
        Route::get('/providers/{provider}/servers', [\App\Http\Controllers\NmiController::class, 'getProviderServers'])->name('providers.servers')->middleware('licensed:mail_infrastructure');
        Route::post('/pools/{pool}/provision', [\App\Http\Controllers\NmiController::class, 'provisionIp'])->name('pools.provision')->middleware('licensed:mail_infrastructure');
    });
});

// Public Webinar Routes (no auth)
Route::prefix('webinar')->name('webinar.')->group(function () {
    Route::get('/{slug}', [\App\Http\Controllers\Public\PublicWebinarController::class, 'register'])->name('register');
    Route::post('/{slug}', [\App\Http\Controllers\Public\PublicWebinarController::class, 'submitRegistration'])->name('register.submit');
    Route::get('/{slug}/thank-you', [\App\Http\Controllers\Public\PublicWebinarController::class, 'thankYou'])->name('thankyou');
    Route::get('/{slug}/watch/{token}', [\App\Http\Controllers\Public\PublicWebinarController::class, 'watch'])->name('watch');
    Route::get('/{slug}/replay/{token}', [\App\Http\Controllers\Public\PublicWebinarController::class, 'replay'])->name('replay');
    Route::get('/{slug}/calendar/{token}', [\App\Http\Controllers\Public\PublicWebinarController::class, 'calendar'])->name('calendar');
    Route::post('/{slug}/leave/{token}', [\App\Http\Controllers\Public\PublicWebinarController::class, 'leave'])->name('leave');
    Route::post('/{slug}/progress/{token}', [\App\Http\Controllers\Public\PublicWebinarController::class, 'trackProgress'])->name('progress');
    Route::get('/{slug}/chat/{token}', [\App\Http\Controllers\Public\PublicWebinarController::class, 'chatFeed'])->name('chat')->middleware('throttle:webinar-chat');
    Route::post('/{slug}/chat/{token}', [\App\Http\Controllers\Public\PublicWebinarController::class, 'chatSend'])->name('chat.send')->middleware('throttle:webinar-chat-send');
    Route::get('/{slug}/auto/{subscriberToken}', [\App\Http\Controllers\Public\PublicWebinarController::class, 'autoRegister'])->name('auto-register')->middleware('signed');
});

// API route for license status (no auth required for setup checks)
Route::get('/api/license/status', [LicenseController::class, 'status'])->name('license.status');

// Webhook for automatic license activation from external system (no auth, public endpoint)
Route::post('/api/license/webhook', [LicenseController::class, 'webhookActivate'])->name('license.webhook');

// Locale switching (works for guests and authenticated users)
Route::post('/locale', [LocaleController::class, 'update'])->name('locale.update');

// Team Invitation Acceptance (public, no auth required)
Route::get('/invitation/{token}', [\App\Http\Controllers\UserManagementController::class, 'acceptInvitation'])->name('invitation.accept');
Route::post('/invitation/{token}', [\App\Http\Controllers\UserManagementController::class, 'completeInvitation'])->name('invitation.complete');


// Tracking Routes
Route::get('/t/open/{message}/{subscriber}/{hash}', [\App\Http\Controllers\TrackingController::class, 'trackOpen'])->name('tracking.open');
Route::get('/t/click/{message}/{subscriber}/{hash}', [\App\Http\Controllers\TrackingController::class, 'trackClick'])->name('tracking.click');

// Read Session Tracking (for email read time)
Route::get('/t/read-start/{message}/{subscriber}/{hash}', [\App\Http\Controllers\TrackingController::class, 'startReadSession'])->name('tracking.read-start');
Route::post('/t/heartbeat', [\App\Http\Controllers\TrackingController::class, 'heartbeat'])->name('tracking.heartbeat');
Route::post('/t/read-end', [\App\Http\Controllers\TrackingController::class, 'endReadSession'])->name('tracking.read-end');

// Page Visit Tracking
Route::post('/t/page', [\App\Http\Controllers\PageVisitController::class, 'track'])->name('tracking.page');
Route::get('/t/page-script/{user}', [\App\Http\Controllers\PageVisitController::class, 'getTrackingScript'])->name('tracking.page-script');
Route::post('/t/link-visitor', [\App\Http\Controllers\PageVisitController::class, 'linkVisitor'])->name('tracking.link-visitor');

// NetSendo Pixel Tracking
Route::prefix('t/pixel')->name('pixel.')->group(function () {
    Route::get('/{userId}', [\App\Http\Controllers\PixelController::class, 'script'])->name('script')->whereNumber('userId');
    Route::post('/event', [\App\Http\Controllers\PixelController::class, 'trackEvent'])->name('event')->middleware('throttle:pixel');
    Route::post('/identify', [\App\Http\Controllers\PixelController::class, 'identify'])->name('identify')->middleware('throttle:pixel');
    Route::post('/batch', [\App\Http\Controllers\PixelController::class, 'batchEvents'])->name('batch')->middleware('throttle:pixel');
});

// Unsubscribe Routes (signed URLs from emails)
Route::get('/unsubscribe/{subscriber}/process-all', [\App\Http\Controllers\UnsubscribeController::class, 'globalUnsubscribeProcess'])->name('subscriber.unsubscribe.global.process');
// [[unsubscribe_now]]: a page with one button that unsubscribes at once (list, or every list)
Route::get('/unsubscribe/{subscriber}/now', [\App\Http\Controllers\UnsubscribeController::class, 'now'])->name('subscriber.unsubscribe.now.global');
Route::get('/unsubscribe/{subscriber}/{list}/now', [\App\Http\Controllers\UnsubscribeController::class, 'now'])->name('subscriber.unsubscribe.now');
Route::get('/unsubscribe/{subscriber}/{list}', [\App\Http\Controllers\UnsubscribeController::class, 'confirm'])->name('subscriber.unsubscribe.confirm');
Route::get('/unsubscribe/{subscriber}/{list}/process', [\App\Http\Controllers\UnsubscribeController::class, 'process'])->name('subscriber.unsubscribe.process');
Route::get('/unsubscribe/{subscriber}', [\App\Http\Controllers\UnsubscribeController::class, 'globalUnsubscribe'])->name('subscriber.unsubscribe.global');
// RFC 8058 one-click: the same signed URLs, POSTed by the mailbox provider with
// List-Unsubscribe=One-Click (CSRF-exempt, see bootstrap/app.php)
Route::post('/unsubscribe/{subscriber}/{list}', [\App\Http\Controllers\UnsubscribeController::class, 'oneClick'])->name('subscriber.unsubscribe.one-click');
Route::post('/unsubscribe/{subscriber}', [\App\Http\Controllers\UnsubscribeController::class, 'globalOneClick'])->name('subscriber.unsubscribe.global.one-click');

// Subscriber Preferences Management (public, signed URLs)
Route::get('/preferences/{subscriber}', [\App\Http\Controllers\SubscriberPreferencesController::class, 'show'])->name('subscriber.preferences');
Route::post('/preferences/{subscriber}', [\App\Http\Controllers\SubscriberPreferencesController::class, 'update'])->name('subscriber.preferences.update');
Route::get('/preferences/{subscriber}/confirm', [\App\Http\Controllers\SubscriberPreferencesController::class, 'confirm'])->name('subscriber.preferences.confirm');
Route::post('/preferences/{subscriber}/confirm', [\App\Http\Controllers\SubscriberPreferencesController::class, 'applyConfirmed'])->name('subscriber.preferences.confirm.apply');

// GDPR Data Deletion (Right to be Forgotten)
Route::post('/preferences/{subscriber}/delete', [\App\Http\Controllers\SubscriberPreferencesController::class, 'requestDeletion'])->name('subscriber.data.delete');
Route::get('/data/delete/{subscriber}/confirm', [\App\Http\Controllers\SubscriberPreferencesController::class, 'confirmDeletion'])->where('subscriber', '[0-9]{1,18}')->name('subscriber.data.delete.confirm');
Route::post('/data/delete/{subscriber}/confirm', [\App\Http\Controllers\SubscriberPreferencesController::class, 'applyDeletion'])->where('subscriber', '[0-9]{1,18}')->name('subscriber.data.delete.apply');

// Subscriber Activation Routes (signed URLs from system emails)
Route::get('/activate/{subscriber}/{list}', [\App\Http\Controllers\ActivationController::class, 'activate'])->name('subscriber.activate');
Route::get('/resubscribe/{subscriber}/{list}', [\App\Http\Controllers\ActivationController::class, 'resubscribe'])->name('subscriber.resubscribe');

// External Pages (Public)
Route::get('/p/{externalPage}', [\App\Http\Controllers\Public\ExternalPageHandlerController::class, 'show'])->name('page.show');

// Public Subscription Forms (no auth)
Route::prefix('subscribe')->name('subscribe.')->group(function () {
    Route::get('/form/{slug}', [\App\Http\Controllers\PublicFormController::class, 'show'])->name('form');
    Route::post('/{slug}', [\App\Http\Controllers\PublicFormController::class, 'submit'])->name('submit');
    Route::get('/js/{slug}', [\App\Http\Controllers\PublicFormController::class, 'javascript'])->name('js');
    Route::get('/success/{slug}', [\App\Http\Controllers\PublicFormController::class, 'success'])->name('success');
    Route::get('/error/{slug}', [\App\Http\Controllers\PublicFormController::class, 'error'])->name('error');
});

// Public Sales Funnel Checkout Routes (no auth)
// The success route comes first and {type} is limited to the payment providers:
// otherwise /checkout/success/{funnel} matched {type}/{product} and answered 404.
Route::get('/checkout/success/{funnel}', [\App\Http\Controllers\Public\SalesFunnelCheckoutController::class, 'success'])->name('sales-funnel.success');
Route::get('/checkout/{type}/{product}', [\App\Http\Controllers\Public\SalesFunnelCheckoutController::class, 'checkout'])
    ->whereIn('type', ['stripe', 'polar', 'tpay'])
    ->whereNumber('product')
    ->name('sales-funnel.checkout');

// CRON Webhook (public, authenticated via token)
Route::match(['get', 'post'], '/api/cron/webhook', [\App\Http\Controllers\CronSettingsController::class, 'webhookTrigger'])->name('cron.webhook');

// CRON Webhook Settings (requires auth)
Route::middleware(['auth'])->group(function () {
    Route::get('/settings/cron/webhook', [\App\Http\Controllers\CronSettingsController::class, 'webhookSettings'])->name('settings.cron.webhook');
    Route::post('/settings/cron/webhook/generate', [\App\Http\Controllers\CronSettingsController::class, 'generateWebhookToken'])->name('settings.cron.webhook.generate');
});

// Email Bounce Webhooks (public; authenticated with the secrets of the mailbox in the URL,
// see BounceWebhookAuthenticator — SendGrid signature, Mailgun HMAC, token for Postmark/generic)
Route::prefix('webhooks/bounce')->name('webhooks.bounce.')->group(function () {
    Route::post('/sendgrid/{mailbox}', [\App\Http\Controllers\Webhooks\BounceController::class, 'sendgrid'])->whereNumber('mailbox')->name('sendgrid');
    Route::post('/postmark/{mailbox}', [\App\Http\Controllers\Webhooks\BounceController::class, 'postmark'])->whereNumber('mailbox')->name('postmark');
    Route::post('/mailgun/{mailbox}', [\App\Http\Controllers\Webhooks\BounceController::class, 'mailgun'])->whereNumber('mailbox')->name('mailgun');
    Route::post('/generic/{mailbox}', [\App\Http\Controllers\Webhooks\BounceController::class, 'generic'])->whereNumber('mailbox')->name('generic');
    // Old URLs without a mailbox cannot be authenticated: logged and rejected with 401
    Route::post('/{provider}', [\App\Http\Controllers\Webhooks\BounceController::class, 'legacy'])
        ->whereIn('provider', \App\Models\Mailbox::BOUNCE_WEBHOOK_PROVIDERS)->name('legacy');
});

// Stripe Webhook (public, Stripe-signature authenticated)
Route::post('/webhooks/stripe', [\App\Http\Controllers\Webhooks\StripeController::class, 'handle'])->name('webhooks.stripe');
// The address of one Stripe connection
Route::post('/webhooks/stripe/{webhookKey}', [\App\Http\Controllers\Webhooks\StripeController::class, 'handleConnection'])
    ->where('webhookKey', '[A-Za-z0-9]+')->name('webhooks.stripe.connection');

// Polar Webhook (public, Polar-signature authenticated)
Route::post('/webhooks/polar', [\App\Http\Controllers\Webhooks\PolarController::class, 'handle'])->name('webhooks.polar');

// Tpay Webhook (public, JWS-signature authenticated)
Route::post('/webhooks/tpay', [\App\Http\Controllers\Webhooks\TpayController::class, 'handle'])->name('webhooks.tpay');

// WooCommerce Webhook (public, API-key authenticated)
Route::post('/webhooks/woocommerce', [\App\Http\Controllers\Webhooks\WooCommerceController::class, 'handle'])->name('webhooks.woocommerce');

// Shopify Webhook (public, HMAC + API-key authenticated)
Route::post('/webhooks/shopify', [\App\Http\Controllers\Webhooks\ShopifyController::class, 'handle'])->name('webhooks.shopify');

// Google Calendar Webhook (public, Google-verified via headers)
Route::post('/webhooks/google-calendar', [\App\Http\Controllers\Webhooks\GoogleCalendarController::class, 'handle'])->name('webhooks.google-calendar');

// Funnel Task Completion Webhook (public, for external quiz/task systems)
Route::prefix('funnel/task')->name('funnel.task.')->group(function () {
    Route::post('/complete', [\App\Http\Controllers\Public\FunnelTaskController::class, 'complete'])->name('complete');
    Route::get('/status', [\App\Http\Controllers\Public\FunnelTaskController::class, 'status'])->name('status');
});

// Funnel Goal Conversion Webhook (public, for external systems like Stripe/WooCommerce)
Route::post('/api/funnel/goal/convert', [\App\Http\Controllers\FunnelGoalController::class, 'convert'])->name('funnel.goal.convert');


require __DIR__.'/auth.php';

// ==================== AFFILIATE PROGRAM ROUTES ====================

use App\Http\Controllers\AffiliateController;
use App\Http\Controllers\AffiliateTrackingController;
use App\Http\Controllers\PartnerAuthController;
use App\Http\Controllers\PartnerPortalController;
use App\Http\Controllers\CrmDashboardController;
use App\Http\Controllers\CrmContactController;
use App\Http\Controllers\CrmCompanyController;
use App\Http\Controllers\CrmDealController;
use App\Http\Controllers\CrmTaskController;
use App\Http\Controllers\CrmImportController;

// ==================== CRM MODULE ====================

Route::middleware(['auth', '2fa'])->prefix('crm')->name('crm.')->group(function () {
    // CRM Dashboard
    Route::get('/', [CrmDashboardController::class, 'index'])->name('dashboard');
    Route::get('/api/stats', [CrmDashboardController::class, 'stats'])->name('api.stats');
    Route::get('/guide', [CrmDashboardController::class, 'guide'])->name('guide');

    // CRM Contacts
    Route::get('contacts/search-subscribers', [CrmContactController::class, 'searchSubscribers'])->name('contacts.search-subscribers');
    Route::get('contacts/search', [CrmContactController::class, 'search'])->name('contacts.search');
    // A contact is edited in a dialog on its own page
    Route::resource('contacts', CrmContactController::class)->except(['edit']);
    Route::post('contacts/{contact}/activity', [CrmContactController::class, 'addActivity'])->name('contacts.activity');
    Route::get('contacts/{contact}/quick-view', [CrmContactController::class, 'quickView'])->name('contacts.quick-view');
    Route::post('contacts/{contact}/send-email', [CrmContactController::class, 'sendEmail'])->name('contacts.send-email');

    // CRM Companies
    Route::get('companies/search', [CrmCompanyController::class, 'search'])->name('companies.search');
    Route::get('companies/lookup', [\App\Http\Controllers\CompanyLookupController::class, 'lookup'])->name('companies.lookup');
    Route::resource('companies', CrmCompanyController::class);
    Route::post('companies/{company}/note', [CrmCompanyController::class, 'addNote'])->name('companies.note');

    // CRM Deals (Kanban)
    Route::get('deals', [CrmDealController::class, 'index'])->name('deals.index');
    Route::post('deals', [CrmDealController::class, 'store'])->name('deals.store');
    Route::put('deals/{deal}', [CrmDealController::class, 'update'])->name('deals.update');
    Route::put('deals/{deal}/stage', [CrmDealController::class, 'updateStage'])->name('deals.updateStage');
    Route::delete('deals/{deal}', [CrmDealController::class, 'destroy'])->name('deals.destroy');
    Route::get('api/pipelines', [CrmDealController::class, 'pipelines'])->name('api.pipelines');

    // CRM Tasks
    Route::get('tasks', [CrmTaskController::class, 'index'])->name('tasks.index');
    Route::post('tasks', [CrmTaskController::class, 'store'])->name('tasks.store');
    Route::post('tasks/close-stale', [CrmTaskController::class, 'closeStale'])->name('tasks.close-stale');
    Route::put('tasks/{task}', [CrmTaskController::class, 'update'])->name('tasks.update');
    Route::delete('tasks/{task}', [CrmTaskController::class, 'destroy'])->name('tasks.destroy');
    Route::post('tasks/{task}/complete', [CrmTaskController::class, 'complete'])->name('tasks.complete');
    Route::post('tasks/{task}/reschedule', [CrmTaskController::class, 'reschedule'])->name('tasks.reschedule');
    Route::post('tasks/{task}/snooze', [CrmTaskController::class, 'snooze'])->name('tasks.snooze');
    Route::post('tasks/{task}/follow-up', [CrmTaskController::class, 'createFollowUp'])->name('tasks.follow-up');
    Route::get('tasks/conflicts', [CrmTaskController::class, 'conflicts'])->name('tasks.conflicts');
    Route::get('tasks/calendar-events', [CrmTaskController::class, 'calendarEvents'])->name('tasks.calendar-events');
    Route::get('tasks/upcoming-meetings', [CrmTaskController::class, 'upcomingMeetings'])->name('tasks.upcoming-meetings');
    Route::post('tasks/{task}/resolve-local', [CrmTaskController::class, 'resolveConflictLocal'])->name('tasks.resolve-local');
    Route::post('tasks/{task}/resolve-remote', [CrmTaskController::class, 'resolveConflictRemote'])->name('tasks.resolve-remote');

    // CRM Follow-up Sequences
    Route::get('sequences', [\App\Http\Controllers\CrmFollowUpSequenceController::class, 'index'])->name('sequences.index');
    Route::get('sequences/create', [\App\Http\Controllers\CrmFollowUpSequenceController::class, 'create'])->name('sequences.create');
    Route::post('sequences', [\App\Http\Controllers\CrmFollowUpSequenceController::class, 'store'])->name('sequences.store');
    Route::post('sequences/restore-defaults', [\App\Http\Controllers\CrmFollowUpSequenceController::class, 'restoreDefaults'])->name('sequences.restore-defaults');
    Route::post('sequences/create-defaults', [\App\Http\Controllers\CrmFollowUpSequenceController::class, 'createDefaults'])->name('sequences.create-defaults');
    Route::get('sequences/{sequence}/edit', [\App\Http\Controllers\CrmFollowUpSequenceController::class, 'edit'])->name('sequences.edit');
    Route::put('sequences/{sequence}', [\App\Http\Controllers\CrmFollowUpSequenceController::class, 'update'])->name('sequences.update');
    Route::delete('sequences/{sequence}', [\App\Http\Controllers\CrmFollowUpSequenceController::class, 'destroy'])->name('sequences.destroy');
    Route::post('sequences/{sequence}/duplicate', [\App\Http\Controllers\CrmFollowUpSequenceController::class, 'duplicate'])->name('sequences.duplicate');
    Route::post('sequences/{sequence}/toggle', [\App\Http\Controllers\CrmFollowUpSequenceController::class, 'toggleActive'])->name('sequences.toggle');
    Route::get('sequences/{sequence}/report', [\App\Http\Controllers\CrmFollowUpSequenceController::class, 'report'])->name('sequences.report');
    Route::post('contacts/{contact}/enroll', [\App\Http\Controllers\CrmFollowUpSequenceController::class, 'enroll'])->name('contacts.enroll');

    // Lead Scoring Configuration
    Route::prefix('scoring')->name('scoring.')->group(function () {
        Route::get('/', [\App\Http\Controllers\LeadScoringController::class, 'index'])->name('index');
        Route::post('/rules', [\App\Http\Controllers\LeadScoringController::class, 'store'])->name('rules.store');
        Route::put('/rules/{rule}', [\App\Http\Controllers\LeadScoringController::class, 'update'])->name('rules.update');
        Route::delete('/rules/{rule}', [\App\Http\Controllers\LeadScoringController::class, 'destroy'])->name('rules.destroy');
        Route::post('/rules/{rule}/toggle', [\App\Http\Controllers\LeadScoringController::class, 'toggle'])->name('rules.toggle');
        Route::post('/reset-defaults', [\App\Http\Controllers\LeadScoringController::class, 'resetDefaults'])->name('reset-defaults');
        Route::get('/analytics', [\App\Http\Controllers\LeadScoringController::class, 'analytics'])->name('analytics');
        Route::post('/toggle-auto-convert', [\App\Http\Controllers\LeadScoringController::class, 'toggleAutoConvert'])->name('toggle-auto-convert');
    });
    Route::get('contacts/{contact}/score-history', [\App\Http\Controllers\LeadScoringController::class, 'contactHistory'])->name('contacts.score-history');

    // CardIntel Agent (Business Card Intelligence)
    Route::prefix('cardintel')->name('cardintel.')->group(function () {
        Route::get('/', [\App\Http\Controllers\CardIntelController::class, 'index'])->name('index');
        Route::post('/scan', [\App\Http\Controllers\CardIntelController::class, 'scan'])->name('scan');
        Route::get('/queue', [\App\Http\Controllers\CardIntelController::class, 'queue'])->name('queue');
        Route::get('/memory', [\App\Http\Controllers\CardIntelController::class, 'memory'])->name('memory');
        Route::get('/settings', [\App\Http\Controllers\CardIntelController::class, 'settings'])->name('settings');
        Route::post('/settings', [\App\Http\Controllers\CardIntelController::class, 'updateSettings'])->name('settings.update');
        Route::get('/api/stats', [\App\Http\Controllers\CardIntelController::class, 'apiStats'])->name('api.stats');
        Route::get('/{scan}', [\App\Http\Controllers\CardIntelController::class, 'show'])->name('show');
        Route::post('/{scan}/action', [\App\Http\Controllers\CardIntelController::class, 'executeAction'])->name('action');
        Route::post('/{scan}/message', [\App\Http\Controllers\CardIntelController::class, 'generateMessage'])->name('message');
        Route::put('/{scan}/extraction', [\App\Http\Controllers\CardIntelController::class, 'updateExtraction'])->name('extraction.update');
    });

    // CRM Import

    Route::get('import', [CrmImportController::class, 'index'])->name('import.index');
    Route::post('import/preview', [CrmImportController::class, 'preview'])->name('import.preview');
    Route::post('import', [CrmImportController::class, 'import'])->name('import.store');
});

// Public Tracking Routes
// User registration referral redirect (sets cookie and redirects to /register)
Route::get('/ref/{code}', [AffiliateTrackingController::class, 'referralRedirect'])->name('affiliate.referral');

Route::get('/t/r/{code}', [AffiliateTrackingController::class, 'redirect'])->name('affiliate.redirect');
Route::post('/api/affiliate/track-click', [AffiliateTrackingController::class, 'trackClick'])->name('affiliate.track-click');
Route::get('/api/affiliate/tracking-script/{programId}', [AffiliateTrackingController::class, 'trackingScript'])->name('affiliate.tracking-script');
Route::get('/api/affiliate/verify-coupon/{code}', [AffiliateTrackingController::class, 'verifyCoupon'])->name('affiliate.verify-coupon');

// Affiliate Owner Panel (authenticated NetSendo users)
Route::middleware(['auth', '2fa'])->prefix('profit/affiliate')->name('affiliate.')->group(function () {
    // Dashboard
    Route::get('/', [AffiliateController::class, 'index'])->name('index');
    Route::get('/api/stats', [AffiliateController::class, 'apiStats'])->name('api.stats');

    // Programs
    Route::get('/programs', [AffiliateController::class, 'programsIndex'])->name('programs.index');
    Route::get('/programs/create', [AffiliateController::class, 'programsCreate'])->name('programs.create');
    Route::post('/programs', [AffiliateController::class, 'programsStore'])->name('programs.store');
    Route::get('/programs/{program}/edit', [AffiliateController::class, 'programsEdit'])->name('programs.edit');
    Route::put('/programs/{program}', [AffiliateController::class, 'programsUpdate'])->name('programs.update');
    Route::delete('/programs/{program}', [AffiliateController::class, 'programsDestroy'])->name('programs.destroy');
    Route::post('/programs/{program}/login-as-partner', [AffiliateController::class, 'loginAsPartner'])->name('programs.login-as-partner');

    // Offers
    Route::get('/offers', [AffiliateController::class, 'offersIndex'])->name('offers.index');
    Route::get('/offers/create', [AffiliateController::class, 'offersCreate'])->name('offers.create');
    Route::post('/offers', [AffiliateController::class, 'offersStore'])->name('offers.store');
    Route::get('/offers/{offer}/edit', [AffiliateController::class, 'offersEdit'])->name('offers.edit');
    Route::put('/offers/{offer}', [AffiliateController::class, 'offersUpdate'])->name('offers.update');
    Route::delete('/offers/{offer}', [AffiliateController::class, 'offersDestroy'])->name('offers.destroy');

    // Affiliates
    Route::get('/affiliates', [AffiliateController::class, 'affiliatesIndex'])->name('affiliates.index');
    Route::get('/affiliates/{affiliate}', [AffiliateController::class, 'affiliatesShow'])->name('affiliates.show');
    Route::post('/affiliates/{affiliate}/approve', [AffiliateController::class, 'affiliatesApprove'])->name('affiliates.approve');
    Route::post('/affiliates/{affiliate}/block', [AffiliateController::class, 'affiliatesBlock'])->name('affiliates.block');

    // Conversions
    Route::get('/conversions', [AffiliateController::class, 'conversionsIndex'])->name('conversions.index');

    // Commissions
    Route::get('/commissions', [AffiliateController::class, 'commissionsIndex'])->name('commissions.index');
    Route::post('/commissions/{commission}/approve', [AffiliateController::class, 'commissionsApprove'])->name('commissions.approve');
    Route::post('/commissions/{commission}/reject', [AffiliateController::class, 'commissionsReject'])->name('commissions.reject');
    Route::post('/commissions/bulk-approve', [AffiliateController::class, 'commissionsBulkApprove'])->name('commissions.bulk-approve');
    Route::post('/commissions/make-payable', [AffiliateController::class, 'commissionsMakePayable'])->name('commissions.make-payable');

    // Payouts
    Route::get('/payouts', [AffiliateController::class, 'payoutsIndex'])->name('payouts.index');
    Route::get('/payouts/create', [AffiliateController::class, 'payoutsCreate'])->name('payouts.create');
    Route::post('/payouts', [AffiliateController::class, 'payoutsStore'])->name('payouts.store');
    Route::post('/payouts/{payout}/complete', [AffiliateController::class, 'payoutsComplete'])->name('payouts.complete');
    Route::get('/payouts/{payout}/export', [AffiliateController::class, 'payoutsExport'])->name('payouts.export');
    Route::get('/payouts/export-payable', [AffiliateController::class, 'payoutsExportPayable'])->name('payouts.export-payable');
});

// Partner Portal Auth (public)
Route::prefix('partners/{program}')->name('partner.')->group(function () {
    Route::get('/join', [PartnerAuthController::class, 'showRegister'])->name('register');
    Route::post('/join', [PartnerAuthController::class, 'register'])->name('register.store');
    Route::get('/login', [PartnerAuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [PartnerAuthController::class, 'login'])->name('login.store');
});

// Partner Portal (authenticated affiliates)
Route::middleware(['affiliate.auth'])->prefix('partner')->name('partner.')->group(function () {
    Route::post('/logout', [PartnerAuthController::class, 'logout'])->name('logout');
    Route::get('/dashboard', [PartnerPortalController::class, 'dashboard'])->name('dashboard');
    Route::get('/offers', [PartnerPortalController::class, 'offers'])->name('offers');
    Route::get('/offers/{offer}', [PartnerPortalController::class, 'offerShow'])->name('offers.show');
    Route::post('/links/generate', [PartnerPortalController::class, 'generateLink'])->name('links.generate');
    Route::get('/links', [PartnerPortalController::class, 'links'])->name('links');
    Route::get('/coupons', [PartnerPortalController::class, 'coupons'])->name('coupons');
    Route::get('/commissions', [PartnerPortalController::class, 'commissions'])->name('commissions');
    Route::get('/payouts', [PartnerPortalController::class, 'payouts'])->name('payouts');
    Route::post('/payouts/settings', [PartnerPortalController::class, 'updatePayoutSettings'])->name('payouts.settings');
    Route::get('/assets', [PartnerPortalController::class, 'assets'])->name('assets');
    Route::get('/team', [PartnerPortalController::class, 'team'])->name('team');
    Route::post('/profile', [PartnerPortalController::class, 'updateProfile'])->name('profile.update');
    Route::post('/password', [PartnerPortalController::class, 'updatePassword'])->name('password.update');
});

// ==================== ADMIN MIGRATION ROUTES ====================
// Web-based migration runner for admins without SSH access
Route::middleware(['auth', '2fa'])->prefix('admin/migrations')->name('admin.migrations.')->group(function () {
    Route::get('/status', [\App\Http\Controllers\Admin\AdminMigrationController::class, 'status'])->name('status');
    Route::post('/run', [\App\Http\Controllers\Admin\AdminMigrationController::class, 'migrate'])->name('run');
});

