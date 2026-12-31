<?php

namespace App\Services\Erasure;

/**
 * What an erasure does with every table of the database. PersonalDataMapTest fails when a
 * table is missing here, ErasureLeavesNothingTest when the lists do not hold.
 *
 * A table stands on one list:
 *
 * - ERASED: the person's rows go. The value is the area of ErasureScope that deletes them, or
 *   `cascade:<table>` when the database does, together with a row of that table.
 * - SWEPT: ContentSweep removes what the rows say about the person, by id or by address.
 * - KEPT: sales, billing, the blocklist and the register of requests stay.
 * - NOT_SEARCHED: may mention the person and is left as it is.
 * - NOT_ABOUT_CONTACTS: has personal data, but not of the people in the contact base.
 * - NO_PERSONAL_DATA: the application stores nothing about a contact there. Text the owner
 *   writes, like templates and the conditions of rules, is not searched.
 */
final class PersonalDataMap
{
    /**
     * ContentSweep also sweeps some of these (crm_tasks, form_submissions, automation_rule_logs,
     * pixel_events, page_visits): besides the person's own rows they hold rows that only mention
     * them.
     *
     * Visits and events that name no subscriber and hold only an IP or browser stay, and so does
     * webinar_analytics without a registration: nothing leads from them to the person.
     *
     * The history of a deal or company (crm_activities) stays with it and can name the person.
     */
    public const ERASED = [
        'subscribers' => 'subscribers',

        'contact_list_subscriber' => 'cascade:subscribers',
        'subscriber_tag' => 'cascade:subscribers',
        'subscriber_field_values' => 'cascade:subscribers',
        'email_opens' => 'cascade:subscribers',
        'email_clicks' => 'cascade:subscribers',
        'email_read_sessions' => 'cascade:subscribers',
        'message_queue_entries' => 'cascade:subscribers',
        'funnel_subscribers' => 'cascade:subscribers',
        'funnel_tasks' => 'cascade:subscribers',
        'funnel_ab_enrollments' => 'cascade:subscribers',
        'funnel_goal_conversions' => 'cascade:subscribers',
        'funnel_step_retries' => 'cascade:funnel_subscribers',
        'automation_inactivity_marks' => 'cascade:subscribers',

        'crm_contacts' => 'cascade:subscribers',
        'crm_follow_up_enrollments' => 'cascade:crm_contacts',
        'lead_score_history' => 'cascade:crm_contacts',
        'message_crm_contact' => 'cascade:crm_contacts',
        'excluded_crm_contact_message' => 'cascade:crm_contacts',
        'crm_activities' => 'crm',
        'crm_tasks' => 'crm',

        'messages' => 'messages',
        'message_attachments' => 'cascade:messages',
        'message_translations' => 'cascade:messages',
        'message_tracked_links' => 'cascade:messages',
        'direct_threads' => 'cascade:subscribers',
        'direct_thread_messages' => 'cascade:direct_threads',

        'form_submissions' => 'forms',

        'webinar_registrations' => 'webinars',
        'webinar_chat_messages' => 'cascade:webinar_registrations',
        'webinar_chat_reactions' => 'cascade:webinar_registrations',
        'webinar_analytics' => 'cascade:webinar_registrations',
        'auto_webinar_chat_scripts' => 'webinars',

        'calendly_events' => 'calendly',

        'subscriber_devices' => 'tracking',
        'pixel_events' => 'tracking',
        'page_visits' => 'tracking',

        'automation_rule_logs' => 'automations',

        'cardintel_scans' => 'cards',
        'cardintel_actions' => 'cascade:cardintel_scans',
        'cardintel_context' => 'cascade:cardintel_scans',
        'cardintel_enrichment' => 'cascade:cardintel_scans',
        'cardintel_extractions' => 'cascade:cardintel_scans',
        'contact_intelligence_records' => 'cards',
    ];

    /** The value is the area the removal is counted in */
    public const SWEPT = [
        'notifications' => 'logs',
        'webhook_logs' => 'logs',
        'api_request_logs' => 'logs',
        'activity_logs' => 'logs',
        'ai_execution_logs' => 'logs',
        'ai_brain_activity_logs' => 'logs',
        'form_integrations' => 'logs',
        'campaign_audits' => 'logs',
        'campaign_audit_issues' => 'logs',
        'brain_connections' => 'logs',
        'brain_operator_tasks' => 'logs',
        'brain_tool_calls' => 'logs',
        'affiliate_clicks' => 'logs',
        'failed_jobs' => 'logs',
        'sales_reaction_items' => 'logs',
    ];

    public const KEPT = [
        'stripe_transactions' => 'Payments are kept for the accounts and possible claims.',
        'polar_transactions' => 'Payments are kept for the accounts and possible claims, with the order as Polar sent it.',
        'tpay_transactions' => 'Payments are kept for the accounts and possible claims.',
        'revenue_events' => 'The sales ledger is kept for the accounts and possible claims.',
        'affiliate_conversions' => 'A sale through a partner is the basis of the commission owed for it.',
        'crm_deals' => 'A deal is the record of a sale of the company, and is unlinked from the person.',
        'crm_companies' => 'It describes a company, not the person who worked with it.',
        'suppression_list' => 'The address stays blocked, so that an import cannot bring the person back.',
        'erasure_requests' => 'The register shows that the request was carried out, and for whom.',
        'stripe_subscriptions' => 'Subscriptions are kept for the accounts and possible claims.',
    ];

    public const NOT_SEARCHED = [
        'ai_conversations' => 'Conversations with Brain stay: the confirmation window says how many mention the address.',
        'ai_conversation_messages' => 'Conversations with Brain stay: removing single messages would break them.',
        'ai_action_plans' => 'Plans of Brain are text written for the owner and are not searched.',
        'ai_action_plan_steps' => 'Steps of the plans of Brain are not searched, like the plans.',
        'ai_goals' => 'Goals are written by the owner and by Brain, and are not searched.',
        'ai_pending_approvals' => 'Approvals repeat the plans of Brain and are not searched, like the plans.',
        'ai_campaign_calendar' => 'The campaign calendar is planning text of Brain and is not searched.',
        'ai_performance_snapshots' => 'What Brain learned from a campaign is its own text and is not searched.',
        'knowledge_entries' => 'The knowledge base, written by the owner and by Brain, is not searched.',
        'knowledge_chunks' => 'These are the pieces of the knowledge base, which is not searched.',
        'brain_attachments' => 'Files added to conversations with Brain stay with the conversation and are not searched.',
        'brain_projects' => 'Projects of Brain are written by the owner and are not searched.',
        'brain_project_resources' => 'Says which lists, mailboxes and products belong to a project; holds no contact.',
        'jobs' => 'A job waits until its time, a text message even weeks ahead. A failed one is swept.',
        'sessions' => 'Visitors of public pages have sessions too. A session expires by itself.',
        'cache' => 'A cached value expires by itself: gender matching keeps addresses and first names for an hour.',
        'cron_job_logs' => 'A scheduler log belongs to no account, and is deleted after 30 days.',
    ];

    public const NOT_ABOUT_CONTACTS = [
        'users' => 'These are the people who sign in to the panel.',
        'password_reset_tokens' => 'These reset the passwords of panel users.',
        'team_invitations' => 'These invite people to work in the panel.',
        'mailboxes' => 'These are the addresses the account sends from.',
        'ai_brain_settings' => 'These are the Brain settings of a panel user, with their Telegram account.',
        'cardintel_settings' => 'These are the settings of the card scanner, chosen by a panel user.',
        'sms_providers' => 'These are the numbers and keys the account sends text messages with.',
        'calendly_integrations' => 'This is the Calendly account of a panel user.',
        'connector_connections' => 'These are the AI apps a panel user has connected.',
        'brain_connection_tools' => 'These describe what the connected tools can do.',
        'user_calendar_connections' => 'This is the calendar of a panel user.',
        'user_zoom_connections' => 'This is the Zoom account of a panel user.',
        'affiliates' => 'These are the partners of an affiliate program, who have accounts of their own.',
        'dedicated_ip_addresses' => 'These are the sending addresses of the server.',
        'inbox_simulations' => 'A deliverability test holds the address of the sender, and the subject and first 500 characters of the tested message.',
        'ab_test_variants' => 'The sender name and address of a variant are those of the account.',
        'names' => 'This is a dictionary of first names used for greetings.',
        'media' => 'These are the files the account uploaded to use in its content.',
        'stripe_connections' => 'These are the Stripe accounts and keys the account takes payments with.',
    ];

    public const NO_PERSONAL_DATA = [
        'ab_tests', 'affiliate_attribution_rules', 'affiliate_commissions', 'affiliate_coupons',
        'affiliate_fraud_flags', 'affiliate_level_rules', 'affiliate_links', 'affiliate_offers',
        'affiliate_payout_items', 'affiliate_payouts', 'affiliate_programs', 'ai_integrations', 'ai_models',
        'api_keys', 'auto_webinar_schedules', 'automation_rules', 'backup_operations', 'brand_palettes',
        'brain_operator_settings', 'brands', 'cache_locks', 'campaign_benchmarks',
        'campaign_plan_steps', 'campaign_plans', 'campaign_recommendations', 'connector_auth_codes',
        'connector_clients', 'connector_tokens', 'contact_list_cron_settings', 'contact_list_groups',
        'contact_list_message', 'contact_list_user', 'contact_lists', 'crm_follow_up_sequences',
        'crm_follow_up_steps', 'crm_pipelines', 'crm_stages', 'cron_settings', 'custom_fields',
        'domain_configurations', 'excluded_contact_list_message', 'external_pages', 'funnel_ab_tests',
        'funnel_ab_variants', 'funnel_steps', 'funnel_templates', 'funnels', 'google_integrations', 'ip_pools',
        'ip_provider_settings', 'job_batches', 'lead_scoring_rules', 'log_settings', 'mcp_status',
        'media_colors', 'media_folders', 'message_field_filters', 'model_has_permissions', 'model_has_roles',
        'permissions', 'plugin_connections', 'polar_products', 'role_has_permissions', 'roles', 'sales_funnels',
        'segments', 'settings', 'stripe_products', 'subscription_forms', 'system_emails', 'system_pages',
        'taggables', 'tags', 'template_blocks', 'template_categories', 'templates', 'tpay_products', 'webhooks',
        'webinar_ctas', 'webinar_products', 'webinar_sessions', 'webinars', 'woocommerce_settings',
        'stripe_events',
    ];
}
