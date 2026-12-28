<?php

namespace App\Http\Controllers;

use App\Services\Erasure\AddressMatcher;
use App\Events\PixelPageVisited;
use App\Events\PixelProductViewed;
use App\Events\PixelAddToCart;
use App\Events\PixelCheckoutStarted;
use App\Models\PixelEvent;
use App\Models\Subscriber;
use App\Models\SubscriberDevice;
use App\Models\User;
use App\Services\DeviceFingerprintService;
use App\Services\LiveVisitorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PixelController extends Controller
{
    protected DeviceFingerprintService $fingerprintService;
    protected LiveVisitorService $liveVisitorService;

    public function __construct(
        DeviceFingerprintService $fingerprintService,
        LiveVisitorService $liveVisitorService
    ) {
        $this->fingerprintService = $fingerprintService;
        $this->liveVisitorService = $liveVisitorService;
    }

    /**
     * Serve the pixel JavaScript
     */
    public function script(int $userId, Request $request)
    {
        // Verify user exists
        $user = User::find($userId);
        if (!$user) {
            return response('console.error("NetSendo Pixel: Invalid user");', 404)
                ->header('Content-Type', 'application/javascript');
        }

        $baseUrl = config('app.url');

        $script = $this->generatePixelScript($userId, $baseUrl);

        return response($script)
            ->header('Content-Type', 'application/javascript')
            ->header('Cache-Control', 'public, max-age=3600'); // 1 hour cache
    }

    /**
     * Track a single event
     */
    public function trackEvent(Request $request)
    {
        // Debug logging for pixel requests
        Log::debug('Pixel trackEvent called', [
            'content_type' => $request->header('Content-Type'),
            'user_id' => $request->integer('user_id'),
            'event_type' => is_string($type = $request->input('event_type')) ? mb_substr($type, 0, 50) : null,
            'ip' => $request->ip(),
        ]);

        $validated = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'visitor_token' => 'required|string|max:64',
            'session_id' => 'nullable|string|max:64',
            'event_type' => 'required|string|max:50',
            'page_url' => 'required|string|max:2048',
            'page_title' => 'nullable|string|max:255',
            'referrer' => 'nullable|string|max:2048',
            // E-commerce fields
            'product_id' => 'nullable|string|max:100',
            'product_name' => 'nullable|string|max:255',
            'product_category' => 'nullable|string|max:255',
            'product_price' => 'nullable|numeric|min:0',
            'product_currency' => 'nullable|string|max:3',
            'cart_value' => 'nullable|numeric|min:0',
            // Engagement
            'time_on_page' => 'nullable|integer|min:0',
            'scroll_depth' => 'nullable|integer|min:0|max:100',
            // Device info
            'screen_resolution' => 'nullable|string|max:20',
            'language' => 'nullable|string|max:10',
            'timezone' => 'nullable|string|max:100',
            // Custom data
            'custom_data' => 'nullable|array',
            // Client IP for proxy scenarios (e.g., n8n)
            'client_ip' => 'nullable|ip',
        ]);

        try {
            // Use client_ip if provided (for proxy scenarios), otherwise use request IP
            $clientIp = $validated['client_ip'] ?? $request->ip();

            // Build device info
            $deviceInfo = $this->fingerprintService->buildDeviceInfo(
                $request->userAgent() ?? '',
                $validated['screen_resolution'] ?? null,
                $validated['language'] ?? null,
                $validated['timezone'] ?? null,
                $clientIp
            );

            // Find or create device
            $device = SubscriberDevice::findOrCreateForVisitor(
                $validated['visitor_token'],
                $validated['user_id'],
                $deviceInfo
            );

            // Log the event
            $event = PixelEvent::logEvent($device, $validated['event_type'], [
                'page_url' => $validated['page_url'],
                'page_title' => $validated['page_title'] ?? null,
                'referrer' => $validated['referrer'] ?? null,
                'product_id' => $validated['product_id'] ?? null,
                'product_name' => $validated['product_name'] ?? null,
                'product_category' => $validated['product_category'] ?? null,
                'product_price' => $validated['product_price'] ?? null,
                'product_currency' => $validated['product_currency'] ?? 'PLN',
                'cart_value' => $validated['cart_value'] ?? null,
                'time_on_page' => $validated['time_on_page'] ?? null,
                'scroll_depth' => $validated['scroll_depth'] ?? null,
                'custom_data' => $validated['custom_data'] ?? null,
                'session_id' => $validated['session_id'] ?? null,
                'ip_address' => $clientIp,
            ]);

            // Dispatch events for automation triggers if subscriber is identified
            if ($device->subscriber_id) {
                $this->dispatchAutomationEvents($device, $event, $validated);
            }

            // Broadcast live visitor for real-time dashboard
            if ($validated['event_type'] === PixelEvent::TYPE_PAGE_VIEW) {
                $this->liveVisitorService->markActive(
                    $validated['user_id'],
                    $validated['visitor_token'],
                    $validated['page_url'],
                    $validated['page_title'] ?? null,
                    $deviceInfo['device_type'] ?? 'desktop',
                    $deviceInfo['browser'] ?? null
                );
            }

            return response()->json([
                'success' => true,
                'event_id' => $event->id,
                'visitor_token' => $device->visitor_token,
            ]);

        } catch (\Exception $e) {
            Log::error('Pixel tracking error', [
                'user_id' => $validated['user_id'],
                'event_type' => $validated['event_type'],
                'error' => AddressMatcher::withoutAddress($e, ''),
            ]);

            return response()->json(['error' => 'Failed to track event'], 500);
        }
    }

    /**
     * Handle batch events (multiple events at once)
     */
    public function batchEvents(Request $request)
    {
        // Debug logging for batch pixel requests
        Log::debug('Pixel batchEvents called', [
            'content_type' => $request->header('Content-Type'),
            'user_id' => $request->integer('user_id'),
            'events_count' => is_array($events = $request->input('events')) ? count($events) : 0,
            'ip' => $request->ip(),
        ]);

        $validated = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'visitor_token' => 'required|string|max:64',
            'session_id' => 'nullable|string|max:64',
            'events' => 'required|array|max:50',
            'events.*.event_type' => 'required|string|max:50',
            'events.*.page_url' => 'required|string|max:2048',
            'events.*.page_title' => 'nullable|string|max:255',
            'events.*.product_id' => 'nullable|string|max:100',
            'events.*.product_name' => 'nullable|string|max:255',
            'events.*.time_on_page' => 'nullable|integer|min:0',
            'events.*.scroll_depth' => 'nullable|integer|min:0|max:100',
            'events.*.custom_data' => 'nullable|array',
            // Device info (sent once)
            'screen_resolution' => 'nullable|string|max:20',
            'language' => 'nullable|string|max:10',
            'timezone' => 'nullable|string|max:100',
            // Client IP for proxy scenarios (e.g., n8n)
            'client_ip' => 'nullable|ip',
        ]);

        try {
            // Use client_ip if provided (for proxy scenarios), otherwise use request IP
            $clientIp = $validated['client_ip'] ?? $request->ip();

            // Build device info
            $deviceInfo = $this->fingerprintService->buildDeviceInfo(
                $request->userAgent() ?? '',
                $validated['screen_resolution'] ?? null,
                $validated['language'] ?? null,
                $validated['timezone'] ?? null,
                $clientIp
            );

            // Find or create device
            $device = SubscriberDevice::findOrCreateForVisitor(
                $validated['visitor_token'],
                $validated['user_id'],
                $deviceInfo
            );

            $eventIds = [];

            foreach ($validated['events'] as $eventData) {
                $event = PixelEvent::logEvent($device, $eventData['event_type'], [
                    'page_url' => $eventData['page_url'],
                    'page_title' => $eventData['page_title'] ?? null,
                    'product_id' => $eventData['product_id'] ?? null,
                    'product_name' => $eventData['product_name'] ?? null,
                    'time_on_page' => $eventData['time_on_page'] ?? null,
                    'scroll_depth' => $eventData['scroll_depth'] ?? null,
                    'custom_data' => $eventData['custom_data'] ?? null,
                    'session_id' => $validated['session_id'] ?? null,
                    'ip_address' => $clientIp,
                ]);

                $eventIds[] = $event->id;

                if ($device->subscriber_id) {
                    $this->dispatchAutomationEvents($device, $event, $eventData);
                }
            }

            return response()->json([
                'success' => true,
                'event_count' => count($eventIds),
                'visitor_token' => $device->visitor_token,
            ]);

        } catch (\Exception $e) {
            Log::error('Pixel batch tracking error', [
                'error' => AddressMatcher::withoutAddress($e, ''),
            ]);

            return response()->json(['error' => 'Failed to track events'], 500);
        }
    }

    /**
     * Identify a visitor with subscriber email
     */
    public function identify(Request $request)
    {
        $validated = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'visitor_token' => 'required|string|max:64',
            'email' => 'required|email',
        ]);

        try {
            $email = strtolower(trim($validated['email']));

            // Find subscriber
            $subscriber = Subscriber::where('email', $email)
                ->where('user_id', $validated['user_id'])
                ->first();

            if (!$subscriber) {
                return response()->json([
                    'success' => false,
                    'message' => 'Subscriber not found',
                ]);
            }

            // Link all devices with this visitor token to the subscriber
            $linkedCount = SubscriberDevice::linkVisitorToSubscriber(
                $validated['visitor_token'],
                $validated['user_id'],
                $subscriber->id
            );

            return response()->json([
                'success' => true,
                'subscriber_id' => $subscriber->id,
                'linked_devices' => $linkedCount,
            ]);

        } catch (\Exception $e) {
            Log::error('Pixel identify error', [
                'error' => AddressMatcher::withoutAddress($e, (string) $validated['email']),
            ]);

            return response()->json(['error' => 'Failed to identify visitor'], 500);
        }
    }

    /**
     * "pixel_return_visit": the identified visitor's previous pixel event was at
     * least a day before this page view. Looked up only when the account has
     * such a rule.
     */
    protected function dispatchReturnVisit(SubscriberDevice $device, PixelEvent $event, string $pageUrl): void
    {
        if (!$device->subscriber_id) {
            return;
        }

        $hasRule = \App\Models\AutomationRule::active()
            ->forTrigger('pixel_return_visit')
            ->forUser((int) $device->user_id)
            ->exists();

        if (!$hasRule) {
            return;
        }

        $previous = PixelEvent::where('subscriber_id', $device->subscriber_id)
            ->where('id', '<', $event->id)
            ->max('occurred_at');

        if (!$previous) {
            return;
        }

        $daysAway = (int) floor(\Carbon\Carbon::parse($previous)->diffInDays($event->occurred_at ?? now(), true));

        if ($daysAway >= 1) {
            event(new \App\Events\PixelReturnVisit($device->subscriber_id, (int) $device->user_id, $pageUrl, $daysAway));
        }
    }

    /**
     * Dispatch automation events based on pixel event type
     */
    protected function dispatchAutomationEvents(
        SubscriberDevice $device,
        PixelEvent $event,
        array $data
    ): void {
        try {
            switch ($event->event_type) {
                case PixelEvent::TYPE_PAGE_VIEW:
                    event(new PixelPageVisited(
                        $device->subscriber_id,
                        $device->id,
                        $data['page_url'],
                        $device->user_id,
                        $data['page_title'] ?? null
                    ));
                    $this->dispatchReturnVisit($device, $event, $data['page_url']);
                    break;

                case PixelEvent::TYPE_PRODUCT_VIEW:
                    event(new PixelProductViewed(
                        $device->subscriber_id,
                        $device->id,
                        $data['page_url'],
                        $device->user_id,
                        $data['product_id'] ?? null,
                        $data['product_name'] ?? null,
                        isset($data['product_price']) ? (float)$data['product_price'] : null
                    ));
                    break;

                case PixelEvent::TYPE_ADD_TO_CART:
                    event(new PixelAddToCart(
                        $device->subscriber_id,
                        $device->id,
                        $device->user_id,
                        $data['product_id'] ?? null,
                        $data['product_name'] ?? null,
                        isset($data['cart_value']) ? (float)$data['cart_value'] : null
                    ));
                    break;

                case PixelEvent::TYPE_CHECKOUT_STARTED:
                    event(new PixelCheckoutStarted(
                        $device->subscriber_id,
                        $device->id,
                        $device->user_id,
                        isset($data['cart_value']) ? (float)$data['cart_value'] : null
                    ));
                    break;
            }
        } catch (\Exception $e) {
            Log::error('Failed to dispatch pixel automation event', [
                'error' => $e->getMessage(),
                'event_type' => $event->event_type,
            ]);
        }
    }

    /**
     * Generate the pixel JavaScript code
     */
    protected function generatePixelScript(int $userId, string $baseUrl): string
    {
        return <<<JS
/**
 * NetSendo Pixel v2.0
 * Professional tracking for marketing automation
 */
(function(window, document) {
    'use strict';

    var NS = window.NetSendo = window.NetSendo || [];

    // Prevent double initialization
    if (NS._initialized) return;

    var config = {
        userId: {$userId},
        apiUrl: '{$baseUrl}/t/pixel',
        batchSize: 10,
        batchTimeout: 5000,
        sessionTimeout: 1800000, // 30 minutes in ms
        maxRetries: 3,
        debug: false
    };

    var state = {
        visitorToken: null,
        sessionId: null,
        eventQueue: [],
        batchTimer: null,
        startTime: Date.now(),
        maxScrollDepth: 0,
        currentUrl: window.location.href,
        pageViewSent: false,
        engagementSent: false
    };

    // ---------- Utility functions ----------

    function log() {
        if (config.debug && console && console.log) {
            console.log.apply(console, ['[NetSendo]'].concat(Array.prototype.slice.call(arguments)));
        }
    }

    function generateUUID() {
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function(c) {
            var r = Math.random() * 16 | 0;
            return (c === 'x' ? r : (r & 0x3 | 0x8)).toString(16);
        });
    }

    // ---------- Visitor Token ----------

    function getVisitorToken() {
        if (state.visitorToken) return state.visitorToken;

        try {
            state.visitorToken = localStorage.getItem('ns_visitor');
        } catch (e) {}

        if (!state.visitorToken) {
            var match = document.cookie.match(/ns_visitor=([^;]+)/);
            if (match) state.visitorToken = match[1];
        }

        if (!state.visitorToken) {
            state.visitorToken = generateUUID();
            saveVisitorToken(state.visitorToken);
        }

        return state.visitorToken;
    }

    function saveVisitorToken(token) {
        try {
            localStorage.setItem('ns_visitor', token);
        } catch (e) {}

        var expires = new Date();
        expires.setFullYear(expires.getFullYear() + 1);
        var cookieStr = 'ns_visitor=' + token + '; expires=' + expires.toUTCString() + '; path=/; SameSite=Lax';
        if (window.location.protocol === 'https:') {
            cookieStr += '; Secure';
        }
        document.cookie = cookieStr;
    }

    // ---------- Session Tracking ----------

    function getSessionId() {
        if (state.sessionId) return state.sessionId;

        try {
            var stored = sessionStorage.getItem('ns_session');
            var ts = sessionStorage.getItem('ns_session_ts');
            if (stored && ts && (Date.now() - parseInt(ts, 10)) < config.sessionTimeout) {
                state.sessionId = stored;
                touchSession();
                return state.sessionId;
            }
        } catch (e) {}

        // Create new session
        state.sessionId = generateUUID();
        touchSession();
        try {
            sessionStorage.setItem('ns_session', state.sessionId);
        } catch (e) {}

        return state.sessionId;
    }

    function touchSession() {
        try {
            sessionStorage.setItem('ns_session_ts', String(Date.now()));
        } catch (e) {}
    }

    // ---------- UTM Parameters ----------

    function getUtmParams() {
        var params = {};
        try {
            var search = window.location.search;
            if (!search) return params;
            var utmKeys = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];
            var urlParams = new URLSearchParams(search);
            utmKeys.forEach(function(key) {
                var val = urlParams.get(key);
                if (val) params[key] = val;
            });
        } catch (e) {}
        return params;
    }

    // ---------- Device Info ----------

    function getDeviceInfo() {
        return {
            screen_resolution: screen.width + 'x' + screen.height,
            language: navigator.language || navigator.userLanguage,
            timezone: Intl.DateTimeFormat().resolvedOptions().timeZone
        };
    }

    // ---------- Retry Queue (localStorage fallback) ----------

    function saveToRetryQueue(endpoint, data) {
        try {
            var queue = JSON.parse(localStorage.getItem('ns_retry_queue') || '[]');
            queue.push({ endpoint: endpoint, data: data, attempts: 0, ts: Date.now() });
            // Keep max 100 items to avoid bloating storage
            if (queue.length > 100) queue = queue.slice(-100);
            localStorage.setItem('ns_retry_queue', JSON.stringify(queue));
        } catch (e) {}
    }

    function processRetryQueue() {
        try {
            var queue = JSON.parse(localStorage.getItem('ns_retry_queue') || '[]');
            if (queue.length === 0) return;

            var remaining = [];
            var toSend = queue.splice(0, 5); // Process up to 5 at a time

            toSend.forEach(function(item) {
                if (item.attempts >= config.maxRetries) return; // Drop after max retries
                item.attempts++;
                sendRequest(item.endpoint, item.data, function(success) {
                    if (!success) {
                        remaining.push(item);
                    }
                });
            });

            localStorage.setItem('ns_retry_queue', JSON.stringify(queue.concat(remaining)));
        } catch (e) {}
    }

    // ---------- Network ----------

    function sendRequest(endpoint, data, callback, useBeacon) {
        var fullData = Object.assign({
            user_id: config.userId,
            visitor_token: getVisitorToken(),
            session_id: getSessionId()
        }, data, getDeviceInfo());

        // Attach UTM params if this is a page_view
        if (data && data.event_type === 'page_view') {
            var utm = getUtmParams();
            if (Object.keys(utm).length > 0) {
                fullData.custom_data = Object.assign(fullData.custom_data || {}, utm);
            }
        }

        if (useBeacon && navigator.sendBeacon) {
            var blob = new Blob([JSON.stringify(fullData)], { type: 'application/json' });
            var sent = navigator.sendBeacon(config.apiUrl + endpoint, blob);
            log('sendBeacon result:', sent);
            if (!sent) {
                saveToRetryQueue(endpoint, fullData);
            }
            if (callback) callback(sent);
            return;
        }

        var xhr = new XMLHttpRequest();
        xhr.open('POST', config.apiUrl + endpoint, true);
        xhr.setRequestHeader('Content-Type', 'application/json');
        xhr.onreadystatechange = function() {
            if (xhr.readyState === 4) {
                log('XHR response:', xhr.status, xhr.responseText);
                var success = xhr.status >= 200 && xhr.status < 300;
                if (!success) {
                    saveToRetryQueue(endpoint, fullData);
                }
                if (callback) callback(success);
            }
        };
        xhr.onerror = function() {
            log('XHR error');
            saveToRetryQueue(endpoint, fullData);
            if (callback) callback(false);
        };
        xhr.send(JSON.stringify(fullData));
    }

    // ---------- Event Queue ----------

    function queueEvent(eventType, eventData) {
        var event = Object.assign({
            event_type: eventType,
            page_url: window.location.href,
            page_title: document.title
        }, eventData || {});

        state.eventQueue.push(event);
        log('Event queued:', eventType, event);

        if (state.eventQueue.length >= config.batchSize) {
            flushEvents();
        } else if (!state.batchTimer) {
            state.batchTimer = setTimeout(flushEvents, config.batchTimeout);
        }
    }

    function flushEvents(useBeacon) {
        if (state.batchTimer) {
            clearTimeout(state.batchTimer);
            state.batchTimer = null;
        }

        if (state.eventQueue.length === 0) return;

        var events = state.eventQueue.splice(0, config.batchSize);

        if (events.length === 1) {
            sendRequest('/event', events[0], null, useBeacon);
        } else {
            sendRequest('/batch', { events: events }, null, useBeacon);
        }
    }

    // ---------- Tracking Functions ----------

    function trackPageView() {
        // Guard: prevent duplicate page_view for the same URL
        if (state.pageViewSent && state.currentUrl === window.location.href) {
            log('Page view already sent for this URL, skipping');
            return;
        }

        state.currentUrl = window.location.href;
        state.pageViewSent = true;
        state.engagementSent = false;
        state.startTime = Date.now();
        state.maxScrollDepth = 0;

        queueEvent('page_view', {
            referrer: document.referrer
        });
    }

    function trackEngagement() {
        // Send engagement data (time on page + scroll depth) as separate event type
        // Guard: only send once per page
        if (state.engagementSent) return;
        state.engagementSent = true;

        var timeOnPage = Math.round((Date.now() - state.startTime) / 1000);
        if (timeOnPage > 1) {
            queueEvent('engagement', {
                time_on_page: timeOnPage,
                scroll_depth: state.maxScrollDepth
            });
            flushEvents(true); // Use sendBeacon for unload events
        }
    }

    function trackScrollDepth() {
        var scrollTop = window.pageYOffset || document.documentElement.scrollTop;
        var docHeight = Math.max(
            document.body.scrollHeight,
            document.documentElement.scrollHeight
        );
        var winHeight = window.innerHeight;
        var scrollPercent = Math.round((scrollTop + winHeight) / docHeight * 100);

        if (scrollPercent > state.maxScrollDepth) {
            state.maxScrollDepth = Math.min(scrollPercent, 100);
        }
    }

    // ---------- SPA Navigation Tracking ----------

    function setupSPATracking() {
        // Listen for browser back/forward
        window.addEventListener('popstate', function() {
            onNavigationChange();
        });

        // Monkey-patch pushState and replaceState
        var originalPushState = history.pushState;
        var originalReplaceState = history.replaceState;

        history.pushState = function() {
            originalPushState.apply(this, arguments);
            onNavigationChange();
        };

        history.replaceState = function() {
            originalReplaceState.apply(this, arguments);
            onNavigationChange();
        };
    }

    function onNavigationChange() {
        // Only track if URL actually changed
        if (state.currentUrl === window.location.href) return;

        log('SPA navigation detected:', window.location.href);

        // Send engagement for previous page before tracking new one
        state.engagementSent = false;
        trackEngagement();

        // Reset state for new page
        state.pageViewSent = false;
        trackPageView();
    }

    // ---------- Auto-Identify from Email Clicks ----------

    function checkAutoIdentify() {
        // Check for ns_sid cookie set by email tracking redirect
        try {
            var match = document.cookie.match(/ns_sid=([^;]+)/);
            if (match) {
                var email = decodeURIComponent(match[1]);
                if (email && email.indexOf('@') > -1) {
                    sendRequest('/identify', { email: email }, function(success) {
                        log('Auto-identify from email click:', success);
                    });
                    // Clear the cookie after identifying
                    document.cookie = 'ns_sid=; expires=Thu, 01 Jan 1970 00:00:00 UTC; path=/;';
                }
            }
        } catch (e) {}
    }

    // ---------- Public API ----------

    NS.push = function(args) {
        if (!Array.isArray(args)) return;

        var command = args[0];
        var data = args[1] || {};

        switch (command) {
            case 'init':
                if (data.userId) config.userId = data.userId;
                if (data.apiUrl) config.apiUrl = data.apiUrl;
                if (data.debug) config.debug = true;
                log('Initialized with config:', config);
                break;

            case 'track':
                var eventType = args[1];
                var eventData = args[2] || {};
                queueEvent(eventType, eventData);
                break;

            case 'identify':
                if (data.email) {
                    sendRequest('/identify', { email: data.email }, function(success) {
                        log('Identify result:', success);
                    });
                }
                break;

            case 'page_view':
                state.pageViewSent = false; // Allow explicit page_view calls
                trackPageView();
                break;

            case 'debug':
                config.debug = true;
                break;
        }
    };

    // ---------- Initialization ----------

    // Process any commands queued before script loaded
    var queue = NS.slice ? NS.slice(0) : [];
    NS.length = 0;
    queue.forEach(function(args) {
        NS.push(args);
    });

    // Auto-track page view
    trackPageView();

    // Track scroll depth
    window.addEventListener('scroll', trackScrollDepth, { passive: true });

    // Track engagement (time on page + scroll) when leaving
    window.addEventListener('beforeunload', trackEngagement);
    document.addEventListener('visibilitychange', function() {
        if (document.visibilityState === 'hidden') {
            trackEngagement();
        }
    });

    // Set up SPA navigation tracking
    setupSPATracking();

    // Auto-identify from email click cookies
    checkAutoIdentify();

    // Process any failed events from previous sessions
    processRetryQueue();

    NS._initialized = true;
    log('Pixel v2.0 loaded for user:', config.userId);

})(window, document);
JS;
    }
}
