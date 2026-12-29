<?php

use App\Http\Controllers\Api\V1\ContactListController;
use App\Http\Controllers\Api\V1\EmailController;
use App\Http\Controllers\Api\V1\SmsController;
use App\Http\Controllers\Api\V1\SubscriberController;
use App\Http\Controllers\Api\V1\TagController;
use App\Http\Controllers\Api\V1\ExportController;
use App\Http\Controllers\Api\V1\ListActivityController;
use App\Http\Controllers\Api\V1\ListExportController;
use App\Http\Controllers\Api\V1\ListHygieneController;
use App\Http\Controllers\Api\V1\ListImportController;
use App\Http\Controllers\Api\V1\ListMembershipController;
use App\Http\Controllers\Api\V1\MessageController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\SuppressionController;
use App\Http\Controllers\Api\V1\AbTestController;
use App\Http\Controllers\Api\V1\FunnelController;
use App\Http\Controllers\Api\McpController;
use Illuminate\Support\Facades\Route;


/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| NetSendo Public API v1
| All routes require API key authentication via Bearer token
| Rate limited to 60 requests per minute per API key
|
*/

Route::prefix('v1')->middleware(['api.key', 'throttle:api', \App\Http\Middleware\LogApiRequest::class])->group(function () {

    // Account Info (for plugin connection testing)
    Route::get('account', [\App\Http\Controllers\Api\V1\AccountController::class, 'show'])
        ->name('api.v1.account');

    // Subscribers (CRUD)
    Route::post('subscribers/batch', [SubscriberController::class, 'batch'])
        ->name('api.v1.subscribers.batch');
    Route::get('subscribers/by-email/{email}', [SubscriberController::class, 'findByEmail'])
        ->name('api.v1.subscribers.by-email');
    Route::post('subscribers/{subscriber}/tags', [SubscriberController::class, 'syncTags'])
        ->name('api.v1.subscribers.sync-tags');
    Route::apiResource('subscribers', SubscriberController::class)
        ->names([
            'index' => 'api.v1.subscribers.index',
            'store' => 'api.v1.subscribers.store',
            'show' => 'api.v1.subscribers.show',
            'update' => 'api.v1.subscribers.update',
            'destroy' => 'api.v1.subscribers.destroy',
        ]);

    // ------------------------------------------------------------------
    // Contact Lists — full management surface (used by the MCP server)
    // ------------------------------------------------------------------

    // Hygiene vocabulary (static; must precede lists/{list} style routes)
    Route::get('lists/hygiene-options', [ListHygieneController::class, 'options'])
        ->name('api.v1.lists.hygiene-options');

    // Read
    Route::get('lists', [ContactListController::class, 'index'])
        ->name('api.v1.lists.index');
    Route::get('lists/{list}', [ContactListController::class, 'show'])
        ->name('api.v1.lists.show');
    Route::get('lists/{list}/stats', [ContactListController::class, 'stats'])
        ->name('api.v1.lists.stats');
    Route::get('lists/{list}/subscribers', [ContactListController::class, 'subscribers'])
        ->name('api.v1.lists.subscribers');

    // Write
    Route::post('lists', [ContactListController::class, 'store'])
        ->name('api.v1.lists.store');
    Route::put('lists/{list}', [ContactListController::class, 'update'])
        ->name('api.v1.lists.update');
    Route::patch('lists/{list}', [ContactListController::class, 'update'])
        ->name('api.v1.lists.patch');
    Route::delete('lists/{list}', [ContactListController::class, 'destroy'])
        ->name('api.v1.lists.destroy');

    // Import (inline CSV / TSV / JSON / plain address list)
    Route::post('lists/{list}/import/preview', [ListImportController::class, 'preview'])
        ->name('api.v1.lists.import.preview');
    Route::post('lists/{list}/import', [ListImportController::class, 'store'])
        ->name('api.v1.lists.import');

    // Export — queued CSV (existing) and inline, cursor-paged data
    Route::post('lists/{list}/export', [ExportController::class, 'export'])
        ->name('api.v1.lists.export');
    Route::get('lists/{list}/export', [ListExportController::class, 'data'])
        ->name('api.v1.lists.export.data');
    Route::get('lists/{list}/export/fields', [ListExportController::class, 'fields'])
        ->name('api.v1.lists.export.fields');

    // Hygiene — analyse, clean, deduplicate, verify deliverability
    Route::get('lists/{list}/hygiene', [ListHygieneController::class, 'analyze'])
        ->name('api.v1.lists.hygiene');
    Route::post('lists/{list}/hygiene/clean', [ListHygieneController::class, 'clean'])
        ->name('api.v1.lists.hygiene.clean');
    Route::post('lists/{list}/hygiene/dedupe', [ListHygieneController::class, 'dedupe'])
        ->name('api.v1.lists.hygiene.dedupe');
    Route::post('lists/{list}/hygiene/verify', [ListHygieneController::class, 'verify'])
        ->name('api.v1.lists.hygiene.verify');

    // Membership — bulk add / remove / status / move / copy / tags
    Route::post('lists/{list}/members', [ListMembershipController::class, 'add'])
        ->name('api.v1.lists.members.add');
    Route::post('lists/{list}/members/remove', [ListMembershipController::class, 'remove'])
        ->name('api.v1.lists.members.remove');
    Route::post('lists/{list}/members/status', [ListMembershipController::class, 'status'])
        ->name('api.v1.lists.members.status');
    Route::post('lists/{list}/members/move', [ListMembershipController::class, 'move'])
        ->name('api.v1.lists.members.move');
    Route::post('lists/{list}/members/copy', [ListMembershipController::class, 'copy'])
        ->name('api.v1.lists.members.copy');
    Route::post('lists/{list}/members/tags', [ListMembershipController::class, 'tags'])
        ->name('api.v1.lists.members.tags');

    // Activity & engagement
    Route::get('lists/{list}/activity', [ListActivityController::class, 'feed'])
        ->name('api.v1.lists.activity');
    Route::get('lists/{list}/engagement', [ListActivityController::class, 'engagement'])
        ->name('api.v1.lists.engagement');
    Route::get('subscribers/{subscriber}/activity', [ListActivityController::class, 'subscriber'])
        ->name('api.v1.subscribers.activity');

    // Suppression list (account-wide do-not-mail)
    Route::get('suppressions', [SuppressionController::class, 'index'])
        ->name('api.v1.suppressions.index');
    Route::post('suppressions', [SuppressionController::class, 'store'])
        ->name('api.v1.suppressions.store');
    Route::delete('suppressions', [SuppressionController::class, 'destroy'])
        ->name('api.v1.suppressions.destroy');

    // Notifications to the account owner
    Route::get('notifications', [NotificationController::class, 'index'])
        ->name('api.v1.notifications.index');
    Route::post('notifications', [NotificationController::class, 'store'])
        ->name('api.v1.notifications.store');

    // Saved segments (read-only; a message targets one with segment_id)
    Route::get('segments', [\App\Http\Controllers\Api\V1\SegmentController::class, 'index'])
        ->name('api.v1.segments.index');
    Route::get('segments/{id}', [\App\Http\Controllers\Api\V1\SegmentController::class, 'show'])
        ->whereNumber('id')
        ->name('api.v1.segments.show');

    // Tags (read-only)
    Route::get('tags', [TagController::class, 'index'])
        ->name('api.v1.tags.index');
    Route::get('tags/{tag}', [TagController::class, 'show'])
        ->name('api.v1.tags.show');

    // Custom Fields
    Route::get('custom-fields', [\App\Http\Controllers\Api\V1\CustomFieldController::class, 'index'])
        ->name('api.v1.custom-fields.index');
    Route::get('custom-fields/placeholders', [\App\Http\Controllers\Api\V1\CustomFieldController::class, 'placeholders'])
        ->name('api.v1.custom-fields.placeholders');
    Route::get('custom-fields/{id}', [\App\Http\Controllers\Api\V1\CustomFieldController::class, 'show'])
        ->name('api.v1.custom-fields.show');

    // Email Operations
    Route::post('email/send', [EmailController::class, 'send'])
        ->name('api.v1.email.send');
    Route::post('email/batch', [EmailController::class, 'batch'])
        ->name('api.v1.email.batch');
    Route::get('email/status/{id}', [EmailController::class, 'status'])
        ->name('api.v1.email.status');
    Route::get('email/mailboxes', [EmailController::class, 'mailboxes'])
        ->name('api.v1.email.mailboxes');

    // SMS Operations
    Route::post('sms/send', [SmsController::class, 'send'])
        ->name('api.v1.sms.send');
    Route::post('sms/batch', [SmsController::class, 'batch'])
        ->name('api.v1.sms.batch');
    Route::get('sms/status/{id}', [SmsController::class, 'status'])
        ->name('api.v1.sms.status');
    Route::get('sms/providers', [SmsController::class, 'providers'])
        ->name('api.v1.sms.providers');

    // Campaigns (Messages)
    Route::post('messages/{message}/lists', [MessageController::class, 'setLists'])
        ->name('api.v1.messages.lists');
    Route::post('messages/{message}/exclusions', [MessageController::class, 'setExclusions'])
        ->name('api.v1.messages.exclusions');
    Route::post('messages/{message}/schedule', [MessageController::class, 'schedule'])
        ->name('api.v1.messages.schedule');
    Route::post('messages/{message}/send', [MessageController::class, 'send'])
        ->name('api.v1.messages.send');
    Route::get('messages/{message}/stats', [MessageController::class, 'stats'])
        ->name('api.v1.messages.stats');
    Route::post('messages/{message}/test', [MessageController::class, 'test'])
        ->name('api.v1.messages.test');
    Route::match(['get', 'post'], 'messages/{message}/preview', [MessageController::class, 'preview'])
        ->name('api.v1.messages.preview');
    Route::post('messages/{message}/duplicate', [MessageController::class, 'duplicate'])
        ->name('api.v1.messages.duplicate');
    Route::post('messages/{message}/toggle-active', [MessageController::class, 'toggleActive'])
        ->name('api.v1.messages.toggle-active');
    Route::get('messages/{message}/recipients-count', [MessageController::class, 'recipientsCount'])
        ->name('api.v1.messages.recipients-count');
    Route::post('messages/{message}/resend-failed', [MessageController::class, 'resendFailed'])
        ->name('api.v1.messages.resend-failed');
    Route::post('messages/{message}/send-to-missed', [MessageController::class, 'sendToMissed'])
        ->name('api.v1.messages.send-to-missed');
    Route::apiResource('messages', MessageController::class)
        ->names([
            'index' => 'api.v1.messages.index',
            'store' => 'api.v1.messages.store',
            'show' => 'api.v1.messages.show',
            'update' => 'api.v1.messages.update',
            'destroy' => 'api.v1.messages.destroy',
        ]);

    // Campaigns (alias for messages - backward compatibility with external MCP clients)
    // External applications may use /campaigns instead of /messages
    Route::post('campaigns/{campaign}/lists', [MessageController::class, 'setLists'])
        ->name('api.v1.campaigns.lists');
    Route::post('campaigns/{campaign}/exclusions', [MessageController::class, 'setExclusions'])
        ->name('api.v1.campaigns.exclusions');
    Route::post('campaigns/{campaign}/schedule', [MessageController::class, 'schedule'])
        ->name('api.v1.campaigns.schedule');
    Route::post('campaigns/{campaign}/send', [MessageController::class, 'send'])
        ->name('api.v1.campaigns.send');
    Route::get('campaigns/{campaign}/stats', [MessageController::class, 'stats'])
        ->name('api.v1.campaigns.stats');
    Route::post('campaigns/{campaign}/test', [MessageController::class, 'test'])
        ->name('api.v1.campaigns.test');
    Route::match(['get', 'post'], 'campaigns/{campaign}/preview', [MessageController::class, 'preview'])
        ->name('api.v1.campaigns.preview');
    Route::post('campaigns/{campaign}/duplicate', [MessageController::class, 'duplicate'])
        ->name('api.v1.campaigns.duplicate');
    Route::post('campaigns/{campaign}/toggle-active', [MessageController::class, 'toggleActive'])
        ->name('api.v1.campaigns.toggle-active');
    Route::get('campaigns/{campaign}/recipients-count', [MessageController::class, 'recipientsCount'])
        ->name('api.v1.campaigns.recipients-count');
    Route::post('campaigns/{campaign}/resend-failed', [MessageController::class, 'resendFailed'])
        ->name('api.v1.campaigns.resend-failed');
    Route::post('campaigns/{campaign}/send-to-missed', [MessageController::class, 'sendToMissed'])
        ->name('api.v1.campaigns.send-to-missed');
    Route::apiResource('campaigns', MessageController::class)
        ->names([
            'index' => 'api.v1.campaigns.index',
            'store' => 'api.v1.campaigns.store',
            'show' => 'api.v1.campaigns.show',
            'update' => 'api.v1.campaigns.update',
            'destroy' => 'api.v1.campaigns.destroy',
        ]);

    // A/B Tests (GOLD): creating, editing and starting need the licence (402 otherwise)
    Route::post('ab-tests/{ab_test}/variants', [AbTestController::class, 'addVariant'])
        ->middleware('licensed:ab_tests')
        ->name('api.v1.ab-tests.variants');
    Route::post('ab-tests/{ab_test}/start', [AbTestController::class, 'start'])
        ->middleware('licensed:ab_tests')
        ->name('api.v1.ab-tests.start');
    Route::post('ab-tests/{ab_test}/end', [AbTestController::class, 'end'])
        ->name('api.v1.ab-tests.end');
    Route::get('ab-tests/{ab_test}/results', [AbTestController::class, 'results'])
        ->name('api.v1.ab-tests.results');
    Route::apiResource('ab-tests', AbTestController::class)
        ->middlewareFor(['store', 'update'], 'licensed:ab_tests')
        ->names([
            'index' => 'api.v1.ab-tests.index',
            'store' => 'api.v1.ab-tests.store',
            'show' => 'api.v1.ab-tests.show',
            'update' => 'api.v1.ab-tests.update',
            'destroy' => 'api.v1.ab-tests.destroy',
        ]);

    // Funnels (Automation Sequences)
    Route::post('funnels/{funnel}/steps', [FunnelController::class, 'addStep'])
        ->name('api.v1.funnels.steps');
    Route::put('funnels/{funnel}/steps/{step}', [FunnelController::class, 'updateStep'])
        ->name('api.v1.funnels.steps.update');
    Route::delete('funnels/{funnel}/steps/{step}', [FunnelController::class, 'destroyStep'])
        ->name('api.v1.funnels.steps.destroy');
    Route::post('funnels/{funnel}/subscribers', [FunnelController::class, 'enrollSubscriber'])
        ->name('api.v1.funnels.subscribers.store');
    Route::post('funnels/{funnel}/activate', [FunnelController::class, 'activate'])
        ->name('api.v1.funnels.activate');
    Route::post('funnels/{funnel}/pause', [FunnelController::class, 'pause'])
        ->name('api.v1.funnels.pause');
    Route::get('funnels/{funnel}/stats', [FunnelController::class, 'stats'])
        ->name('api.v1.funnels.stats');
    Route::apiResource('funnels', FunnelController::class)
        ->names([
            'index' => 'api.v1.funnels.index',
            'store' => 'api.v1.funnels.store',
            'show' => 'api.v1.funnels.show',
            'update' => 'api.v1.funnels.update',
            'destroy' => 'api.v1.funnels.destroy',
        ]);

    Route::get('webhooks/events', [\App\Http\Controllers\Api\V1\WebhookController::class, 'availableEvents'])
        ->name('api.v1.webhooks.events');
    Route::post('webhooks/{webhook}/test', [\App\Http\Controllers\Api\V1\WebhookController::class, 'test'])
        ->name('api.v1.webhooks.test');
    Route::post('webhooks/{webhook}/regenerate-secret', [\App\Http\Controllers\Api\V1\WebhookController::class, 'regenerateSecret'])
        ->name('api.v1.webhooks.regenerate-secret');
    Route::apiResource('webhooks', \App\Http\Controllers\Api\V1\WebhookController::class)
        ->names([
            'index' => 'api.v1.webhooks.index',
            'store' => 'api.v1.webhooks.store',
            'show' => 'api.v1.webhooks.show',
            'update' => 'api.v1.webhooks.update',
            'destroy' => 'api.v1.webhooks.destroy',
        ]);

    // ------------------------------------------------------------------
    // Configuration surfaces for AI agents (MCP)
    // ------------------------------------------------------------------

    // System emails and system pages (copy-on-write: global defaults + per-list overrides, addressed by slug)
    Route::get('system-emails', [\App\Http\Controllers\Api\V1\SystemEmailController::class, 'index'])
        ->name('api.v1.system-emails.index');
    Route::get('system-emails/{slug}', [\App\Http\Controllers\Api\V1\SystemEmailController::class, 'show'])
        ->where('slug', '[A-Za-z0-9_-]+')->name('api.v1.system-emails.show');
    Route::put('system-emails/{slug}/active', [\App\Http\Controllers\Api\V1\SystemEmailController::class, 'setActive'])
        ->where('slug', '[A-Za-z0-9_-]+')->name('api.v1.system-emails.active');
    Route::put('system-emails/{slug}', [\App\Http\Controllers\Api\V1\SystemEmailController::class, 'update'])
        ->where('slug', '[A-Za-z0-9_-]+')->name('api.v1.system-emails.update');
    Route::delete('system-emails/{slug}', [\App\Http\Controllers\Api\V1\SystemEmailController::class, 'destroy'])
        ->where('slug', '[A-Za-z0-9_-]+')->name('api.v1.system-emails.destroy');
    Route::get('system-pages', [\App\Http\Controllers\Api\V1\SystemPageController::class, 'index'])
        ->name('api.v1.system-pages.index');
    Route::get('system-pages/{slug}', [\App\Http\Controllers\Api\V1\SystemPageController::class, 'show'])
        ->where('slug', '[A-Za-z0-9_-]+')->name('api.v1.system-pages.show');
    Route::put('system-pages/{slug}', [\App\Http\Controllers\Api\V1\SystemPageController::class, 'update'])
        ->where('slug', '[A-Za-z0-9_-]+')->name('api.v1.system-pages.update');
    Route::delete('system-pages/{slug}', [\App\Http\Controllers\Api\V1\SystemPageController::class, 'destroy'])
        ->where('slug', '[A-Za-z0-9_-]+')->name('api.v1.system-pages.destroy');

    // Email templates, categories and the builder's saved blocks
    Route::get('template-categories', [\App\Http\Controllers\Api\V1\TemplateController::class, 'categories'])
        ->name('api.v1.template-categories.index');
    Route::get('template-blocks/types', [\App\Http\Controllers\Api\V1\TemplateBlockController::class, 'types'])
        ->name('api.v1.template-blocks.types');
    Route::apiResource('template-blocks', \App\Http\Controllers\Api\V1\TemplateBlockController::class)
        ->except(['show'])
        ->parameters(['template-blocks' => 'id'])
        ->names([
            'index' => 'api.v1.template-blocks.index',
            'store' => 'api.v1.template-blocks.store',
            'update' => 'api.v1.template-blocks.update',
            'destroy' => 'api.v1.template-blocks.destroy',
        ]);
    Route::post('templates/{id}/duplicate', [\App\Http\Controllers\Api\V1\TemplateController::class, 'duplicate'])
        ->whereNumber('id')
        ->name('api.v1.templates.duplicate');
    Route::post('templates/{id}/preview', [\App\Http\Controllers\Api\V1\TemplateController::class, 'preview'])
        ->whereNumber('id')
        ->name('api.v1.templates.preview');
    Route::apiResource('templates', \App\Http\Controllers\Api\V1\TemplateController::class)
        ->parameters(['templates' => 'id'])
        ->names([
            'index' => 'api.v1.templates.index',
            'store' => 'api.v1.templates.store',
            'show' => 'api.v1.templates.show',
            'update' => 'api.v1.templates.update',
            'destroy' => 'api.v1.templates.destroy',
        ]);

    // Automation rules ("when trigger, if conditions, do actions")
    Route::get('automations/options', [\App\Http\Controllers\Api\V1\AutomationRuleController::class, 'options'])
        ->name('api.v1.automations.options');
    Route::post('automations/{automation}/toggle', [\App\Http\Controllers\Api\V1\AutomationRuleController::class, 'toggle'])
        ->name('api.v1.automations.toggle');
    Route::post('automations/{automation}/duplicate', [\App\Http\Controllers\Api\V1\AutomationRuleController::class, 'duplicate'])
        ->name('api.v1.automations.duplicate');
    Route::get('automations/{automation}/logs', [\App\Http\Controllers\Api\V1\AutomationRuleController::class, 'logs'])
        ->name('api.v1.automations.logs');
    Route::apiResource('automations', \App\Http\Controllers\Api\V1\AutomationRuleController::class)
        ->names([
            'index' => 'api.v1.automations.index',
            'store' => 'api.v1.automations.store',
            'show' => 'api.v1.automations.show',
            'update' => 'api.v1.automations.update',
            'destroy' => 'api.v1.automations.destroy',
        ]);

    // Tags and custom fields — write endpoints (reads are registered above;
    // the methods differ, so `custom-fields/placeholders` still resolves)
    Route::post('tags', [TagController::class, 'store'])
        ->name('api.v1.tags.store');
    Route::match(['put', 'patch'], 'tags/{tag}', [TagController::class, 'update'])
        ->whereNumber('tag')
        ->name('api.v1.tags.update');
    Route::delete('tags/{tag}', [TagController::class, 'destroy'])
        ->whereNumber('tag')
        ->name('api.v1.tags.destroy');
    Route::post('custom-fields', [\App\Http\Controllers\Api\V1\CustomFieldController::class, 'store'])
        ->name('api.v1.custom-fields.store');
    Route::match(['put', 'patch'], 'custom-fields/{id}', [\App\Http\Controllers\Api\V1\CustomFieldController::class, 'update'])
        ->whereNumber('id')
        ->name('api.v1.custom-fields.update');
    Route::delete('custom-fields/{id}', [\App\Http\Controllers\Api\V1\CustomFieldController::class, 'destroy'])
        ->whereNumber('id')
        ->name('api.v1.custom-fields.destroy');

    // List sending schedule (CRON) and account-level list defaults
    Route::get('lists/{list}/cron-settings', [\App\Http\Controllers\Api\V1\ListCronSettingsController::class, 'show'])
        ->name('api.v1.lists.cron-settings.show');
    Route::put('lists/{list}/cron-settings', [\App\Http\Controllers\Api\V1\ListCronSettingsController::class, 'update'])
        ->name('api.v1.lists.cron-settings.update');
    Route::get('settings/list-defaults', [\App\Http\Controllers\Api\V1\ListDefaultsController::class, 'show'])
        ->name('api.v1.settings.list-defaults.show');
    Route::put('settings/list-defaults', [\App\Http\Controllers\Api\V1\ListDefaultsController::class, 'update'])
        ->name('api.v1.settings.list-defaults.update');

    // Subscription forms
    Route::get('forms', [\App\Http\Controllers\Api\V1\FormController::class, 'index'])
        ->name('api.v1.forms.index');
    Route::post('forms', [\App\Http\Controllers\Api\V1\FormController::class, 'store'])
        ->name('api.v1.forms.store');
    Route::get('forms/{form}', [\App\Http\Controllers\Api\V1\FormController::class, 'show'])
        ->name('api.v1.forms.show');
    Route::put('forms/{form}', [\App\Http\Controllers\Api\V1\FormController::class, 'update'])
        ->name('api.v1.forms.update');
    Route::patch('forms/{form}', [\App\Http\Controllers\Api\V1\FormController::class, 'update'])
        ->name('api.v1.forms.patch');
    Route::delete('forms/{form}', [\App\Http\Controllers\Api\V1\FormController::class, 'destroy'])
        ->name('api.v1.forms.destroy');
    Route::post('forms/{form}/duplicate', [\App\Http\Controllers\Api\V1\FormController::class, 'duplicate'])
        ->name('api.v1.forms.duplicate');

    // External Pages (read-only, for integrations like WooCommerce)
    Route::get('external-pages', [\App\Http\Controllers\Api\V1\ExternalPageController::class, 'index'])
        ->name('api.v1.external-pages.index');

    // Plugin Version Management
    Route::get('plugin/check-version', [\App\Http\Controllers\Api\V1\PluginVersionController::class, 'check'])
        ->name('api.v1.plugin.check-version');
    Route::post('plugin/heartbeat', [\App\Http\Controllers\Api\V1\PluginVersionController::class, 'heartbeat'])
        ->name('api.v1.plugin.heartbeat');
    Route::get('plugin/connections', [\App\Http\Controllers\Api\V1\PluginVersionController::class, 'connections'])
        ->name('api.v1.plugin.connections');
    Route::delete('plugin/connections/{id}', [\App\Http\Controllers\Api\V1\PluginVersionController::class, 'destroy'])
        ->name('api.v1.plugin.connections.destroy');
    Route::post('plugin/connections/{id}/disconnect', [\App\Http\Controllers\Api\V1\PluginVersionController::class, 'disconnect'])
        ->name('api.v1.plugin.connections.disconnect');
});

// Public Download Route (Signed)
Route::prefix('v1')->middleware('throttle:api')->group(function () {
    Route::get('exports/download', [ExportController::class, 'download'])
        ->name('api.v1.exports.download');
});

// List-level subscription API (uses list-specific API key, not global)
Route::prefix('v1/lists/{list}')->middleware('throttle:api')->group(function () {
    Route::post('subscribe', [\App\Http\Controllers\Api\ListSubscriptionController::class, 'subscribe'])
        ->name('api.v1.lists.subscribe');
    Route::post('unsubscribe', [\App\Http\Controllers\Api\ListSubscriptionController::class, 'unsubscribe'])
        ->name('api.v1.lists.unsubscribe');
});

// MCP Connection Test (for AI assistants and external tools)
Route::get('mcp/test', [McpController::class, 'test'])
    ->middleware(['api.key', 'throttle:api'])
    ->name('api.mcp.test');

// ============================================================================
// External Webhook Endpoints (Public, No Auth)
// ============================================================================

// Calendly Webhook (for receiving booking notifications)
Route::post('webhooks/calendly', [\App\Http\Controllers\Webhooks\CalendlyController::class, 'handle'])
    ->name('api.webhooks.calendly');

// AutoTag Pro - Purchase Webhook (for e-commerce integrations)
// Requires API key authentication for security
Route::post('webhooks/purchase', \App\Http\Controllers\Api\PurchaseWebhookController::class)
    ->middleware(['api.key', 'throttle:api'])
    ->name('api.webhooks.purchase');

// ============================================================================
// Telegram Bot Webhook (Public, No Auth - TelegramController checks Telegram's secret token)
// ============================================================================
Route::post('telegram/webhook', [\App\Http\Controllers\TelegramController::class, 'webhook'])
    ->name('api.telegram.webhook');

// ============================================================================
// NetSendo Brain API (Authenticated)
// ============================================================================
// Every route needs a Brain scope on the key: brain:read for
// reading, brain:write (which includes brain:read) for anything that changes Brain or
// makes it act. A key scoped to, say, subscribers:read gets 403 here.
Route::prefix('v1/brain')->middleware(['api.key:brain:read', 'throttle:api'])->group(function () {

    // Conversations
    Route::get('conversations', [\App\Http\Controllers\BrainController::class, 'conversations'])
        ->name('api.v1.brain.conversations');
    Route::get('conversations/{id}', [\App\Http\Controllers\BrainController::class, 'conversation'])
        ->name('api.v1.brain.conversations.show');

    // Knowledge Base
    Route::get('knowledge', [\App\Http\Controllers\BrainController::class, 'knowledge'])
        ->name('api.v1.brain.knowledge.index');

    // Projects
    Route::get('projects', [\App\Http\Controllers\BrainProjectController::class, 'index'])
        ->name('api.v1.brain.projects.index');
    Route::get('projects/{id}', [\App\Http\Controllers\BrainProjectController::class, 'read'])
        ->whereNumber('id')
        ->name('api.v1.brain.projects.show');
    Route::get('projects/{id}/resources', [\App\Http\Controllers\BrainProjectController::class, 'resources'])
        ->whereNumber('id')
        ->name('api.v1.brain.projects.resources');

    // Action Plans
    Route::get('plans', [\App\Http\Controllers\BrainController::class, 'plans'])
        ->name('api.v1.brain.plans.index');
    Route::get('plans/{id}', [\App\Http\Controllers\BrainController::class, 'plan'])
        ->name('api.v1.brain.plans.show');

    // Settings (the stored Telegram token and research keys are never returned)
    Route::get('settings', [\App\Http\Controllers\BrainController::class, 'settings'])
        ->name('api.v1.brain.settings');
});

Route::prefix('v1/brain')->middleware(['api.key:brain:write', 'throttle:api'])->group(function () {

    // Chat
    Route::post('chat', [\App\Http\Controllers\BrainController::class, 'chat'])
        ->name('api.v1.brain.chat');

    // Conversations
    Route::post('conversations', [\App\Http\Controllers\BrainController::class, 'storeConversation'])
        ->name('api.v1.brain.conversations.store');
    Route::put('conversations/{id}', [\App\Http\Controllers\BrainController::class, 'updateConversation'])
        ->name('api.v1.brain.conversations.update');
    Route::delete('conversations/{id}', [\App\Http\Controllers\BrainController::class, 'destroyConversation'])
        ->name('api.v1.brain.conversations.destroy');

    // Knowledge Base
    Route::post('knowledge', [\App\Http\Controllers\BrainController::class, 'storeKnowledge'])
        ->name('api.v1.brain.knowledge.store');
    Route::put('knowledge/{id}', [\App\Http\Controllers\BrainController::class, 'updateKnowledge'])
        ->name('api.v1.brain.knowledge.update');
    Route::delete('knowledge/{id}', [\App\Http\Controllers\BrainController::class, 'deleteKnowledge'])
        ->name('api.v1.brain.knowledge.destroy');

    // Projects
    Route::post('projects', [\App\Http\Controllers\BrainProjectController::class, 'store'])
        ->name('api.v1.brain.projects.store');
    Route::put('projects/{id}', [\App\Http\Controllers\BrainProjectController::class, 'update'])
        ->whereNumber('id')
        ->name('api.v1.brain.projects.update');
    Route::put('projects/{id}/resources', [\App\Http\Controllers\BrainProjectController::class, 'updateResources'])
        ->whereNumber('id')
        ->name('api.v1.brain.projects.resources.update');
    Route::post('projects/{id}/archive', [\App\Http\Controllers\BrainProjectController::class, 'archive'])
        ->whereNumber('id')
        ->name('api.v1.brain.projects.archive');
    Route::delete('projects/{id}', [\App\Http\Controllers\BrainProjectController::class, 'destroy'])
        ->whereNumber('id')
        ->name('api.v1.brain.projects.destroy');

    // Action Plans
    Route::post('plans/{id}/approve', [\App\Http\Controllers\BrainController::class, 'approvePlan'])
        ->name('api.v1.brain.plans.approve');

    // Settings
    Route::put('settings', [\App\Http\Controllers\BrainController::class, 'updateSettings'])
        ->name('api.v1.brain.settings.update');

    // Telegram Integration (GOLD, Brain autonomy; disconnecting stays open)
    Route::post('telegram/link-code', [\App\Http\Controllers\BrainController::class, 'generateTelegramLinkCode'])
        ->middleware('licensed:brain_autonomy')
        ->name('api.v1.brain.telegram.link-code');
    Route::post('telegram/disconnect', [\App\Http\Controllers\BrainController::class, 'disconnectTelegram'])
        ->name('api.v1.brain.telegram.disconnect');
    Route::post('telegram/test', [\App\Http\Controllers\BrainController::class, 'testTelegramBot'])
        ->middleware('licensed:brain_autonomy')
        ->name('api.v1.brain.telegram.test');
    Route::post('telegram/set-webhook', [\App\Http\Controllers\TelegramController::class, 'setWebhook'])
        ->middleware('licensed:brain_autonomy')
        ->name('api.v1.brain.telegram.set-webhook');
});

