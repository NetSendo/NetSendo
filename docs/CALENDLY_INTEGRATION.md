# Calendly Integration

This document describes how to set up and use the Calendly integration in NetSendo.

## Overview

The Calendly integration allows you to:

- **Sync booking events** from Calendly to NetSendo
- **Automatically create CRM contacts** when someone books a meeting
- **Add invitees to mailing lists** with optional tags
- **Create CRM tasks** for follow-up actions

## Setup Instructions

### Step 1: Create a Calendly OAuth App

1. Go to [Calendly Integrations](https://calendly.com/integrations/api_webhooks)
2. Click **"Create OAuth App"**
3. Fill in the required details:
   - **App Name:** NetSendo (or your preferred name)
   - **Redirect URI:** `https://your-domain.com/settings/calendly/callback`
4. Click **"Create"**
5. On the confirmation screen, copy:
   - **Client ID**
   - **Client Secret**

> **Note:** The Client Secret is only shown once. Save it securely!

### Step 2: Connect in NetSendo

1. Go to **Settings → Calendly** in NetSendo
2. Click **"Connect with Calendly"**
3. Enter your:
   - **Client ID** (from Step 1)
   - **Client Secret** (from Step 1)
4. Click **"Connect"**
5. You will be redirected to Calendly to authorize the connection
6. After authorization, you'll be redirected back to NetSendo

### Step 3: Configure Integration Settings

After connecting, configure how bookings should be handled:

#### CRM Integration

- **Create CRM contacts:** Automatically create contacts for new invitees
- **Default status:** Set the initial status for new contacts ("Lead", "Prospect" or "Client")
- **Create tasks:** Automatically create follow-up tasks for bookings
- **Default owner:** Assign new contacts and meeting tasks to a specific team member. Without one, the task goes to the contact's own owner, then to the user who connected Calendly

#### Mailing List Integration

- **Add to lists:** Automatically add invitees to selected mailing lists. Someone who had unsubscribed from a list is not added to it again
- **Blocklist:** A booking takes the address off your blocklist, as signing up through a form does
- **Apply tags:** Add specific tags to new subscribers

#### Event Type Mappings

- Configure different settings for each Calendly event type
- Map specific event types to specific lists and tags

## How It Works

### Webhook Flow

```
Calendly Booking → Webhook → NetSendo → CRM Contact + Mailing List + Task
```

1. User books a meeting via Calendly
2. Calendly sends a webhook notification to NetSendo
3. NetSendo processes the booking:
   - Creates/updates CRM contact (if enabled)
   - Adds subscriber to mailing lists (if enabled)
   - Creates CRM task (if enabled)

### Supported Events

| Event                     | Description               |
| ------------------------- | ------------------------- |
| `invitee.created`         | New booking created       |
| `invitee.canceled`        | Booking canceled          |
| `invitee_no_show.created` | Invitee marked as no-show |

## Security

### Credential Storage

- All API credentials (Client ID, Client Secret) are **encrypted at rest** using Laravel's encryption
- OAuth tokens are automatically refreshed when they expire

### Webhook Verification

- NetSendo creates the webhook subscription with a signing key of its own for every connection. Calendly never returns the key, so NetSendo keeps it, **encrypted at rest**
- A delivery is processed only when its `Calendly-Webhook-Signature` header holds a valid HMAC-SHA256 signature made with the key of the connection it is for, not older than 5 minutes. Everything else gets `401` and changes nothing
- The key decides which connection a delivery belongs to, also when the same Calendly user is connected in several NetSendo accounts
- Every subscription has its own address (`/api/webhooks/calendly?v=…`), because Calendly takes only one subscription per address and user. Do not redirect it: Calendly treats a redirect as a failed delivery

### Renewing a Connection

A connection that cannot take bookings shows **Needs renewing** in **Settings → Calendly**, with a **Renew the connection** button. It creates a new subscription with a new key and then removes the old one; settings and bookings stay as they are. This applies to connections made before NetSendo kept the key, and to connections whose access to Calendly was lost.

Connections made before NetSendo kept the key are renewed by the scheduler (`php artisan calendly:renew-webhooks`, every five minutes). A renewal that fails is tried again after an hour and then once a day; after the second failure the user gets a notification in the panel. A subscription that delivers to another host than `APP_URL` is left as it is, because it may belong to the server the database was copied from: renew it with the button.

If the renewal fails because the access was revoked, connect the same Calendly account again. The existing connection takes over the new access and keeps its settings and bookings.

Calendly retries a refused delivery for up to 24 hours and then switches the subscription off. **Check the webhook** in the connection's menu finds such a subscription and replaces it.

## Troubleshooting

### Common Issues

#### "405 Method Not Allowed" Error

- **Cause:** Route cache is stale
- **Solution:** Run `php artisan route:clear && php artisan route:cache`

#### "Table already exists" Error

- **Cause:** Migration running on a database with existing tables
- **Solution:** This is now automatically handled. Run `php artisan migrate` again.

#### "Calendly webhook refused" in Webhook Logs

- **Cause:** The delivery is not signed with the key of an active connection. The connection may need renewing, or a subscription left over in Calendly from an earlier connection is still sending
- **Solution:** Open **Settings → Calendly** and click **Renew the connection** where it is shown, or **Check the webhook** in the connection's menu. Make sure that the server's clock is right: signatures older than 5 minutes are refused

#### Token Expired

- **Cause:** OAuth tokens expire periodically
- **Solution:** Tokens are automatically refreshed. If issues persist, connect the same Calendly account again: the connection keeps its settings and bookings.

### Debugging

Check logs for webhook processing:

```bash
tail -f storage/logs/laravel.log | grep Calendly
```

## API Reference

### Webhook Endpoint

```
POST /api/webhooks/calendly
```

### OAuth Callback

```
GET /settings/calendly/callback
```

### Settings Endpoints

```
GET  /settings/calendly           # View integration settings
POST /settings/calendly/connect   # Start OAuth flow
POST /settings/calendly/{id}/disconnect   # Remove integration
PUT  /settings/calendly/{id}/settings     # Update settings
```

## Event Type Mappings

You can configure different behaviors for each Calendly event type:

```json
{
  "event_type_mappings": {
    "https://api.calendly.com/event_types/abc123": {
      "list_ids": [1, 2],
      "tag_ids": [5, 6],
      "crm_status": "hot_lead"
    }
  }
}
```

## Requirements

- Laravel 10+
- PHP 8.2+
- Valid Calendly OAuth App
- HTTPS (required for OAuth redirect and webhooks)
