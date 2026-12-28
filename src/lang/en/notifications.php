<?php

/**
 * English translations - Notifications
 */

return [
    'title' => 'Notifications',
    'no_notifications' => 'No notifications',
    'mark_all_read' => 'Mark all as read',
    'view_all' => 'View all',
    'just_now' => 'Just now',
    'minutes_ago' => ':count minute ago|:count minutes ago',
    'hours_ago' => ':count hour ago|:count hours ago',
    'days_ago' => ':count day ago|:count days ago',

    // Notification types
    'new_subscriber' => 'New Subscriber',
    'new_subscriber_message' => ':email joined list ":list"',

    'campaign_sent' => 'Campaign Sent',
    'campaign_sent_message' => 'Campaign ":name" was sent to :count recipients',

    'campaign_scheduled' => 'Campaign Scheduled',
    'campaign_scheduled_message' => 'Campaign ":name" scheduled for :date',

    'automation_executed' => 'Automation Executed',
    'automation_executed_message' => 'Automation ":name" was triggered',

    'smtp_error' => 'Email Delivery Issue',

    'license_expiring' => 'License Expiring Soon',
    'license_expiring_message' => 'Your license expires in :days days. Renew now to avoid interruption.',

    'form_submission' => 'Form Submission',
    'form_submission_message' => 'New submission on form ":form"',

    'welcome' => 'Welcome to NetSendo!',
    'welcome_message' => 'Your account is ready. Start by creating your first mailing list.',

    'erasure_request_new' => 'New data erasure request',
    'erasure_request_new_message' => 'A person in your database asked for their data to be erased. You will find the details in the Erasure requests tab.',
    'erasure_request_completed' => "A person's data has been erased",
    'erasure_request_completed_message' => 'The person confirmed the request and their data has been erased. You will find the entry in the Erasure requests tab.',
    'calendly_renewal_failed' => 'Bookings from Calendly are not coming in',
    'calendly_renewal_failed_message' => 'NetSendo could not renew the connection with Calendly by itself (:account). Open Settings → Calendly and click "Renew the connection".',
];
