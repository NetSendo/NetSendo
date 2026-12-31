<script setup>
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout.vue";
import { Head, useForm, usePage, router } from "@inertiajs/vue3";
import { ref, computed, onMounted, onBeforeUnmount } from "vue";
import { useI18n } from "vue-i18n";
import axios from "axios";
import { useDateTime } from "@/Composables/useDateTime";
import { useLicense } from "@/Composables/useLicense";
import GoldOfferNote from "@/Components/License/GoldOfferNote.vue";

const { t } = useI18n();
const { locale, formatDate: formatDateBase } = useDateTime();

const props = defineProps({
    licenseActive: Boolean,
    licensePlan: String,
    licenseKey: String,
    licenseExpiresAt: String,
    licenseEmail: String,
    licenseDomain: String,
    appVersion: String,
    plans: Object,
    // GOLD is bought in the NetSendo store and activated here automatically
    goldPurchaseAvailable: Boolean,
    goldPurchasePending: Boolean,
});

const page = usePage();

// GOLD for 0 USD while the store's "First Thousand" programme is open (shared
// `license.offer`); null otherwise, and everything below shows the regular price
const { offer: goldOffer } = useLicense();

// State
const isLoading = ref(false);
const showManualInput = ref(false);
const requestSent = ref(false);
const errorMessage = ref("");
const successMessage = ref("");
const showComingSoonModal = ref(false);
const showLicenseKey = ref(false);
// Key entry while a licence is active (a GOLD key from an email replaces SILVER)
const showKeyEntry = ref(false);

// Polling state
const isPolling = ref(false);
const pollingProgress = ref(0);
const pollingMessage = ref("");
let pollingInterval = null;
let pollingTimeout = null;

// Poll for license activation (called after requesting SILVER)
const pollForLicense = () => {
    const maxDuration = 90000; // 90 seconds
    const pollInterval = 5000; // 5 seconds
    const startTime = Date.now();

    isPolling.value = true;
    pollingMessage.value = t("license.waiting_for_activation");

    const checkLicenseStatus = async () => {
        try {
            const elapsed = Date.now() - startTime;
            pollingProgress.value = Math.min(
                100,
                (elapsed / maxDuration) * 100,
            );

            const response = await axios.get(route("license.status"));

            if (response.data.active) {
                // License activated! Stop polling and redirect
                stopPolling();
                successMessage.value = t("license.auto_activated_success");
                setTimeout(() => {
                    router.visit(route("dashboard"));
                }, 1500);
                return;
            }

            // Check if we've exceeded max duration
            if (Date.now() - startTime >= maxDuration) {
                stopPolling();
                pollingMessage.value = "";
                showManualInput.value = true;
                errorMessage.value = t("license.polling_timeout");
            }
        } catch (error) {
            console.error("Polling error:", error);
        }
    };

    // Start polling
    pollingInterval = setInterval(checkLicenseStatus, pollInterval);

    // Set timeout to stop polling after max duration
    pollingTimeout = setTimeout(() => {
        stopPolling();
        showManualInput.value = true;
        errorMessage.value = t("license.polling_timeout");
    }, maxDuration);

    // Initial check
    checkLicenseStatus();
};

const stopPolling = () => {
    isPolling.value = false;
    pollingProgress.value = 0;
    if (pollingInterval) {
        clearInterval(pollingInterval);
        pollingInterval = null;
    }
    if (pollingTimeout) {
        clearTimeout(pollingTimeout);
        pollingTimeout = null;
    }
};

// Masked license key for display
const maskedLicenseKey = computed(() => {
    if (!props.licenseKey) return "";
    if (showLicenseKey.value) return props.licenseKey;
    // Show first 8 and last 8 characters
    const key = props.licenseKey;
    if (key.length <= 20) return "*".repeat(key.length);
    return (
        key.substring(0, 8) +
        "*".repeat(key.length - 16) +
        key.substring(key.length - 8)
    );
});

// Form for manual license activation
const activateForm = useForm({
    license_key: "",
});

// Plan cards: what each plan includes comes from config('netsendo.plans') (the `plans`
// prop), so this page, the GOLD checks (App\Licensing\Feature) and the pricing on
// netsendo.com list the same things
const planSections = (plan) =>
    Object.entries(props.plans?.[plan]?.sections || {}).map(([section, items]) => ({
        title: t(`license.plan_sections.${plan.toLowerCase()}.${section}`),
        items: items.map((item) => t(`license.plan_features.${item}`)),
    }));

const planCards = computed(() => [
    {
        key: "SILVER",
        name: t("license.plans.silver.name"),
        price: t("license.plans.silver.price"),
        priceSuffix: t("license.plans.silver.suffix"),
        description: t("license.plans.silver.description"),
        color: "from-slate-400 to-slate-600",
        badgeColor: "bg-slate-500",
        sections: planSections("SILVER"),
        summary: [
            t("license.plans.silver.summary_1"),
            t("license.plans.silver.summary_2"),
        ],
        buttonText: t("license.plans.silver.select"),
        buttonAction: "request",
    },
    {
        key: "GOLD",
        name: t("license.plans.gold.name"),
        price: goldOffer.value
            ? t("license.first_thousand.price", { price: goldOffer.value.price })
            : t("license.plans.gold.price"),
        priceSuffix: goldOffer.value
            ? t("license.first_thousand.programme")
            : t("license.plans.gold.suffix"),
        description: t("license.plans.gold.description"),
        color: "from-yellow-400 to-amber-600",
        badgeColor: "bg-gradient-to-r from-yellow-400 to-amber-500",
        popular: true,
        coming_soon: !props.goldPurchaseAvailable,
        sections: planSections("GOLD"),
        summary: [t("license.plans.gold.summary")],
        buttonText: !props.goldPurchaseAvailable
            ? t("license.coming_soon")
            : goldOffer.value
              ? t("license.first_thousand.cta", { price: goldOffer.value.price })
              : t("license.plans.gold.select"),
        buttonAction: "stripe",
    },
]);

// Request SILVER license
const requestSilverLicense = async () => {
    isLoading.value = true;
    errorMessage.value = "";
    successMessage.value = "";

    try {
        const response = await axios.post(route("license.request-silver"), {
            email: page.props.auth.user?.email || "",
        });

        const data = response.data;

        if (data.success) {
            if (data.auto_activated) {
                successMessage.value = data.message;
                // Redirect to dashboard after a short delay
                setTimeout(() => {
                    router.visit(route("dashboard"));
                }, 1500);
            } else {
                // License will be sent via webhook - start polling
                requestSent.value = true;
                successMessage.value = t("license.request_sent_polling");
                pollForLicense();
            }
        } else {
            errorMessage.value = data.message || t("license.generic_error");
            showManualInput.value = true;
        }
    } catch (error) {
        errorMessage.value = t("license.request_error");
        showManualInput.value = true;
    } finally {
        isLoading.value = false;
    }
};

// Handle plan button click
const handlePlanAction = (plan) => {
    if (plan.buttonAction === "request") {
        requestSilverLicense();
    } else if (plan.buttonAction === "stripe") {
        if (props.goldPurchaseAvailable) {
            buyGold();
        } else {
            // Coming soon - show message
            successMessage.value = t("license.gold_coming_soon_msg");
        }
    }
};

// GOLD purchase in the NetSendo store. The order page opens in a new tab; this page asks
// the server every few seconds whether the payment went through and GOLD is active.
// Waiting never locks the button: a closed tab can be reopened by clicking again, and the
// wait can be cancelled.
const goldWaiting = ref(false);
const goldStarting = ref(false);

// An order in the programme has no payment to wait for: the status texts say "order" then
const purchaseText = (name) =>
    t(goldOffer.value ? `license.first_thousand.${name}` : `license.gold_purchase_${name}`);
let goldTimer = null;
let goldDeadline = 0;

const stopGoldPolling = () => {
    if (goldTimer) clearTimeout(goldTimer);
    goldTimer = null;
    goldWaiting.value = false;
};

const pollGoldPurchase = async () => {
    try {
        const { data } = await axios.post(route("license.claim-gold"));
        if (data.status === "activated") {
            stopGoldPolling();
            errorMessage.value = "";
            successMessage.value = t("license.gold_activated");
            setTimeout(() => router.visit(route("license.index")), 1500);
            return;
        }
        if (data.status === "inactive" || data.status === "none") {
            stopGoldPolling();
            if (data.status === "inactive") {
                errorMessage.value = t("license.gold_purchase_inactive");
            } else {
                // The purchase was closed another way (GOLD entered or sent to this
                // installation, or cancelled): fresh props show the licence as it is now
                successMessage.value = "";
                router.reload({ preserveScroll: true });
            }
            return;
        }
    } catch (error) {
        // temporary problem: keep trying until the deadline
    }
    if (Date.now() < goldDeadline) {
        goldTimer = setTimeout(pollGoldPurchase, 5000);
    } else {
        stopGoldPolling();
        successMessage.value = purchaseText("later");
    }
};

const startGoldPolling = (message = "waiting") => {
    stopGoldPolling();
    goldWaiting.value = true;
    errorMessage.value = "";
    successMessage.value = purchaseText(message);
    goldDeadline = Date.now() + 15 * 60 * 1000;
    goldTimer = setTimeout(pollGoldPurchase, 3000);
};

const buyGold = async () => {
    if (goldStarting.value) return;
    goldStarting.value = true;
    // Open the tab during the click, so pop-up blockers allow it
    const tab = window.open("", "_blank");
    try {
        const { data } = await axios.post(route("license.buy-gold"));
        if (tab) {
            tab.location = data.url;
        } else {
            window.location.href = data.url;
            return;
        }
        startGoldPolling();
    } catch (error) {
        if (tab) tab.close();
        errorMessage.value = t("license.gold_purchase_error");
    } finally {
        goldStarting.value = false;
    }
};

// The order tab was closed without paying: stop waiting (a purchase can be started again)
const cancelGold = async () => {
    stopGoldPolling();
    errorMessage.value = "";
    try {
        await axios.post(route("license.cancel-gold"));
        successMessage.value = purchaseText("cancelled");
    } catch (error) {
        successMessage.value = "";
    }
};

onMounted(() => {
    const returned = new URLSearchParams(window.location.search).get("purchase") === "return";
    if (returned) startGoldPolling();
    // A purchase started earlier (maybe in a tab that is closed now)
    else if (props.goldPurchasePending) startGoldPolling("pending");
});
onBeforeUnmount(stopGoldPolling);

// Submit manual license activation
const submitActivation = () => {
    errorMessage.value = "";
    activateForm.post(route("license.activate"), {
        preserveScroll: true,
        onError: (errors) => {
            // With an active licence the error shows under the key field
            if (errors.license_key && !props.licenseActive) {
                errorMessage.value = errors.license_key;
            }
        },
    });
};

// Format expiration date
const formattedExpiresAt = computed(() => {
    if (!props.licenseExpiresAt) return null;
    try {
        return formatDateBase(props.licenseExpiresAt, null, {
            year: "numeric",
            month: "long",
            day: "numeric",
        });
    } catch {
        return props.licenseExpiresAt;
    }
});

// Check if GOLD license is expired
const isGoldExpired = computed(() => {
    if (props.licensePlan !== "GOLD" || !props.licenseExpiresAt) return false;
    return new Date() > new Date(props.licenseExpiresAt);
});

// Manual license status check
const isCheckingStatus = ref(false);
const checkStatusMessage = ref("");
const checkStatusError = ref(false);

const checkLicenseStatus = async () => {
    isCheckingStatus.value = true;
    checkStatusMessage.value = "";
    checkStatusError.value = false;

    try {
        const response = await axios.post(route("license.check-status"));

        const data = response.data;

        if (data.deactivated) {
            // License was deactivated - reload page
            checkStatusError.value = true;
            checkStatusMessage.value = t("license.status_deactivated");
            setTimeout(() => {
                router.reload();
            }, 2000);
        } else if (data.valid) {
            checkStatusMessage.value = t("license.status_verified");
        } else if (data.has_license && !data.checked) {
            checkStatusError.value = true;
            checkStatusMessage.value =
                data.message || t("license.status_check_failed");
        } else {
            checkStatusError.value = true;
            checkStatusMessage.value =
                data.message || t("license.status_invalid");
        }
    } catch (error) {
        checkStatusError.value = true;
        checkStatusMessage.value = t("license.status_check_error");
    } finally {
        isCheckingStatus.value = false;
    }
};
</script>

<template>
    <AuthenticatedLayout>
        <template #header>
            <h2
                class="text-xl font-semibold leading-tight text-gray-800 dark:text-gray-200"
            >
                {{ $t("license.title") }}
            </h2>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-5xl sm:px-6 lg:px-8">
                <!-- GOLD purchase status for an active (SILVER) licence -->
                <div
                    v-if="licenseActive && !isGoldExpired && (goldWaiting || successMessage || errorMessage)"
                    class="mb-6 flex items-start gap-3 rounded-xl border px-4 py-3 text-sm"
                    :class="
                        errorMessage
                            ? 'border-red-200 bg-red-50 text-red-700 dark:border-red-800 dark:bg-red-900/20 dark:text-red-300'
                            : 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-700 dark:bg-amber-900/20 dark:text-amber-200'
                    "
                    role="status"
                    aria-live="polite"
                >
                    <svg v-if="goldWaiting" class="mt-0.5 h-4 w-4 shrink-0 animate-spin" fill="none" viewBox="0 0 24 24">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z" />
                    </svg>
                    <span class="flex-1">{{ errorMessage || successMessage }}</span>
                    <button
                        v-if="goldWaiting"
                        type="button"
                        @click="cancelGold"
                        class="shrink-0 font-medium underline hover:no-underline"
                    >
                        {{ $t("license.gold_purchase_cancel") }}
                    </button>
                </div>

                <!-- Already activated - Active License Status -->
                <div
                    v-if="licenseActive && !isGoldExpired"
                    class="mb-8 overflow-hidden rounded-2xl bg-white shadow-xl dark:bg-gray-800"
                >
                    <!-- Header with gradient -->
                    <div
                        :class="[
                            'px-6 py-8 text-white',
                            licensePlan === 'GOLD'
                                ? 'bg-gradient-to-r from-yellow-400 via-amber-500 to-orange-500'
                                : 'bg-gradient-to-r from-slate-500 to-slate-700',
                        ]"
                    >
                        <div class="flex items-center gap-5">
                            <div
                                class="flex h-16 w-16 items-center justify-center rounded-full bg-white/20 backdrop-blur-sm"
                            >
                                <svg
                                    class="h-8 w-8"
                                    fill="none"
                                    stroke="currentColor"
                                    viewBox="0 0 24 24"
                                >
                                    <path
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"
                                    />
                                </svg>
                            </div>
                            <div>
                                <h3 class="text-2xl font-bold">
                                    {{
                                        $t("license.active_status", {
                                            plan: licensePlan,
                                        })
                                    }}
                                </h3>
                                <p class="mt-1 text-white/80">
                                    <template v-if="licensePlan === 'SILVER'">
                                        {{ $t("license.lifetime_license") }}
                                    </template>
                                    <template v-else>
                                        {{
                                            $t("license.expires_at", {
                                                date:
                                                    formattedExpiresAt ||
                                                    $t("license.expires_never"),
                                            })
                                        }}
                                    </template>
                                </p>
                            </div>
                        </div>
                    </div>

                    <!-- License details -->
                    <div class="p-6">
                        <div class="mb-6 space-y-4">
                            <!-- License Key -->
                            <div
                                v-if="licenseKey"
                                class="rounded-lg bg-gray-50 p-4 dark:bg-gray-700/50"
                            >
                                <div
                                    class="flex items-center justify-between mb-2"
                                >
                                    <span
                                        class="text-sm font-medium text-gray-500 dark:text-gray-400"
                                        >{{
                                            $t("license.license_key_label")
                                        }}</span
                                    >
                                    <button
                                        @click="
                                            showLicenseKey = !showLicenseKey
                                        "
                                        class="text-xs text-indigo-600 hover:text-indigo-500 dark:text-indigo-400 flex items-center gap-1"
                                    >
                                        <svg
                                            v-if="!showLicenseKey"
                                            class="w-4 h-4"
                                            fill="none"
                                            stroke="currentColor"
                                            viewBox="0 0 24 24"
                                        >
                                            <path
                                                stroke-linecap="round"
                                                stroke-linejoin="round"
                                                stroke-width="2"
                                                d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"
                                            />
                                            <path
                                                stroke-linecap="round"
                                                stroke-linejoin="round"
                                                stroke-width="2"
                                                d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"
                                            />
                                        </svg>
                                        <svg
                                            v-else
                                            class="w-4 h-4"
                                            fill="none"
                                            stroke="currentColor"
                                            viewBox="0 0 24 24"
                                        >
                                            <path
                                                stroke-linecap="round"
                                                stroke-linejoin="round"
                                                stroke-width="2"
                                                d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"
                                            />
                                        </svg>
                                        {{
                                            showLicenseKey
                                                ? $t("license.hide")
                                                : $t("license.show")
                                        }}
                                    </button>
                                </div>
                                <code
                                    class="block text-sm text-gray-700 dark:text-gray-300 font-mono break-all"
                                    >{{ maskedLicenseKey }}</code
                                >
                            </div>

                            <!-- Domain -->
                            <div
                                v-if="licenseDomain"
                                class="flex items-center justify-between text-sm"
                            >
                                <span
                                    class="text-gray-500 dark:text-gray-400"
                                    >{{ $t("license.domain") }}</span
                                >
                                <span
                                    class="font-medium text-gray-900 dark:text-white"
                                    >{{ licenseDomain }}</span
                                >
                            </div>

                            <!-- Email -->
                            <div
                                v-if="licenseEmail"
                                class="flex items-center justify-between text-sm"
                            >
                                <span
                                    class="text-gray-500 dark:text-gray-400"
                                    >{{ $t("license.email") }}</span
                                >
                                <span
                                    class="font-medium text-gray-900 dark:text-white"
                                    >{{ licenseEmail }}</span
                                >
                            </div>
                        </div>

                        <div
                            class="mb-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4"
                        >
                            <span
                                class="text-sm text-gray-500 dark:text-gray-400"
                            >
                                {{
                                    $t("license.app_version", {
                                        version: appVersion,
                                    })
                                }}
                            </span>

                            <!-- Manual License Verification -->
                            <div class="flex items-center gap-3">
                                <button
                                    @click="checkLicenseStatus"
                                    :disabled="isCheckingStatus"
                                    class="inline-flex items-center gap-2 rounded-lg bg-gray-100 px-4 py-2 text-sm font-medium text-gray-700 transition-all hover:bg-gray-200 disabled:opacity-50 dark:bg-gray-700 dark:text-gray-300 dark:hover:bg-gray-600"
                                >
                                    <svg
                                        v-if="isCheckingStatus"
                                        class="h-4 w-4 animate-spin"
                                        fill="none"
                                        viewBox="0 0 24 24"
                                    >
                                        <circle
                                            class="opacity-25"
                                            cx="12"
                                            cy="12"
                                            r="10"
                                            stroke="currentColor"
                                            stroke-width="4"
                                        ></circle>
                                        <path
                                            class="opacity-75"
                                            fill="currentColor"
                                            d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"
                                        ></path>
                                    </svg>
                                    <svg
                                        v-else
                                        class="h-4 w-4"
                                        fill="none"
                                        stroke="currentColor"
                                        viewBox="0 0 24 24"
                                    >
                                        <path
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            stroke-width="2"
                                            d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"
                                        />
                                    </svg>
                                    {{
                                        isCheckingStatus
                                            ? $t("license.checking_status")
                                            : $t("license.check_status")
                                    }}
                                </button>

                                <!-- Status message -->
                                <span
                                    v-if="checkStatusMessage"
                                    :class="[
                                        'text-sm font-medium',
                                        checkStatusError
                                            ? 'text-red-600 dark:text-red-400'
                                            : 'text-green-600 dark:text-green-400',
                                    ]"
                                >
                                    {{ checkStatusMessage }}
                                </span>
                            </div>
                        </div>

                        <!-- EULA Link -->
                        <div class="mb-4">
                            <a
                                href="https://netsendo.com/en/legal/eula"
                                target="_blank"
                                class="inline-flex items-center gap-2 text-sm text-indigo-600 hover:text-indigo-500 dark:text-indigo-400 dark:hover:text-indigo-300"
                            >
                                <svg
                                    class="h-4 w-4"
                                    fill="none"
                                    stroke="currentColor"
                                    viewBox="0 0 24 24"
                                >
                                    <path
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                                    />
                                </svg>
                                {{ $t("license.view_eula") }}
                                <svg
                                    class="h-3 w-3"
                                    fill="none"
                                    stroke="currentColor"
                                    viewBox="0 0 24 24"
                                >
                                    <path
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"
                                    />
                                </svg>
                            </a>
                        </div>

                        <!-- Key entry with an active licence: a GOLD key from an email
                             (bought on netsendo.com or granted) replaces the current one -->
                        <div class="mb-4">
                            <button
                                v-if="!showKeyEntry"
                                type="button"
                                @click="showKeyEntry = true"
                                class="inline-flex items-center gap-2 text-sm font-medium text-indigo-600 hover:text-indigo-500 hover:underline dark:text-indigo-400 dark:hover:text-indigo-300"
                            >
                                <svg
                                    class="h-4 w-4"
                                    fill="none"
                                    stroke="currentColor"
                                    viewBox="0 0 24 24"
                                >
                                    <path
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"
                                    />
                                </svg>
                                {{
                                    licensePlan === "GOLD"
                                        ? $t("license.replace_key")
                                        : $t("license.have_gold_key")
                                }}
                            </button>
                            <form
                                v-else
                                @submit.prevent="submitActivation"
                                class="rounded-xl border border-gray-200 p-4 dark:border-gray-700"
                            >
                                <label
                                    for="license-key-entry"
                                    class="block text-sm font-medium text-gray-700 dark:text-gray-300"
                                >
                                    {{ $t("license.license_key_label") }}
                                </label>
                                <p
                                    class="mb-2 mt-1 text-xs text-gray-500 dark:text-gray-400"
                                >
                                    {{
                                        $t("license.key_entry_desc", {
                                            plan: licensePlan,
                                        })
                                    }}
                                </p>
                                <textarea
                                    id="license-key-entry"
                                    v-model="activateForm.license_key"
                                    required
                                    rows="2"
                                    class="w-full rounded-lg border border-gray-300 px-3 py-2 font-mono text-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/20 dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                                    :placeholder="
                                        $t('license.license_key_placeholder')
                                    "
                                ></textarea>
                                <p
                                    v-if="activateForm.errors.license_key"
                                    class="mt-2 text-sm text-red-500"
                                >
                                    {{ activateForm.errors.license_key }}
                                </p>
                                <div class="mt-3 flex flex-wrap items-center gap-3">
                                    <button
                                        type="submit"
                                        :disabled="
                                            activateForm.processing ||
                                            !activateForm.license_key
                                        "
                                        class="rounded-lg bg-gradient-to-r from-indigo-600 to-purple-600 px-5 py-2 text-sm font-semibold text-white shadow transition-all hover:shadow-lg disabled:opacity-50"
                                    >
                                        {{
                                            activateForm.processing
                                                ? $t("license.activating")
                                                : $t("license.activate_button")
                                        }}
                                    </button>
                                    <button
                                        type="button"
                                        @click="
                                            showKeyEntry = false;
                                            activateForm.reset();
                                            activateForm.clearErrors();
                                        "
                                        class="text-sm text-gray-500 hover:underline dark:text-gray-400"
                                    >
                                        {{ $t("common.cancel") }}
                                    </button>
                                </div>
                            </form>
                        </div>

                        <!-- Upgrade to GOLD option for SILVER users -->
                        <div
                            v-if="licensePlan === 'SILVER'"
                            class="mt-8 overflow-hidden rounded-2xl border border-amber-200 bg-gradient-to-b from-yellow-50 to-white shadow-lg dark:border-amber-900/30 dark:from-yellow-900/10 dark:to-gray-800"
                        >
                            <div
                                class="relative bg-gradient-to-r from-yellow-400 to-amber-600 px-6 py-4 text-white"
                            >
                                <div class="flex items-center justify-between">
                                    <div class="flex items-center gap-3">
                                        <div
                                            class="rounded-full bg-white/20 p-2 backdrop-blur-sm"
                                        >
                                            <svg
                                                class="h-6 w-6 text-white"
                                                fill="none"
                                                viewBox="0 0 24 24"
                                                stroke="currentColor"
                                            >
                                                <path
                                                    stroke-linecap="round"
                                                    stroke-linejoin="round"
                                                    stroke-width="2"
                                                    d="M13 10V3L4 14h7v7l9-11h-7z"
                                                />
                                            </svg>
                                        </div>
                                        <h4 class="text-xl font-bold">
                                            {{ $t("license.upgrade_to_gold") }}
                                        </h4>
                                    </div>
                                    <div
                                        class="rounded-full bg-white/20 px-3 py-1 text-xs font-bold uppercase tracking-wider backdrop-blur-sm"
                                    >
                                        Premium
                                    </div>
                                </div>
                            </div>

                            <div class="p-6 md:p-8">
                                <div class="mb-6">
                                    <p
                                        class="text-lg font-medium text-gray-900 dark:text-white"
                                    >
                                        {{ $t("license.plans.gold.summary") }}
                                    </p>
                                    <p
                                        class="mt-2 text-gray-600 dark:text-gray-400"
                                    >
                                        {{
                                            $t("license.plans.gold.description")
                                        }}
                                    </p>
                                </div>

                                <div class="grid gap-6 md:grid-cols-2">
                                    <div
                                        v-for="(section, idx) in planCards.find(
                                            (p) => p.key === 'GOLD',
                                        )?.sections || []"
                                        :key="idx"
                                        class="rounded-xl bg-amber-50/50 p-4 dark:bg-amber-900/10"
                                    >
                                        <h5
                                            class="mb-3 font-bold text-amber-700 dark:text-amber-500 uppercase text-xs tracking-wider"
                                        >
                                            {{ section.title }}
                                        </h5>
                                        <ul class="space-y-2">
                                            <li
                                                v-for="item in section.items"
                                                :key="item"
                                                class="flex items-start gap-2"
                                            >
                                                <div
                                                    class="mt-0.5 flex h-4 w-4 flex-shrink-0 items-center justify-center rounded-full text-amber-500"
                                                >
                                                    <svg
                                                        class="h-4 w-4"
                                                        fill="none"
                                                        stroke="currentColor"
                                                        viewBox="0 0 24 24"
                                                    >
                                                        <path
                                                            stroke-linecap="round"
                                                            stroke-linejoin="round"
                                                            stroke-width="2"
                                                            d="M5 13l4 4L19 7"
                                                        />
                                                    </svg>
                                                </div>
                                                <span
                                                    class="text-sm text-gray-700 dark:text-gray-300"
                                                    >{{ item }}</span
                                                >
                                            </li>
                                        </ul>
                                    </div>
                                </div>

                                <div
                                    class="mt-8 flex flex-col items-center justify-between gap-4 rounded-xl border border-amber-100 bg-white p-6 shadow-sm dark:border-amber-900/20 dark:bg-gray-800/50 md:flex-row"
                                >
                                    <!-- While the "First Thousand" programme is open: 0 USD and its terms -->
                                    <div v-if="goldOffer" class="md:max-w-md">
                                        <div class="flex flex-wrap items-baseline gap-x-2">
                                            <span
                                                class="text-3xl font-bold text-gray-900 dark:text-white"
                                                >{{
                                                    $t("license.first_thousand.price", {
                                                        price: goldOffer.price,
                                                    })
                                                }}</span
                                            >
                                            <span
                                                class="text-gray-500 dark:text-gray-400"
                                                >{{
                                                    $t("license.first_thousand.programme")
                                                }}</span
                                            >
                                        </div>
                                        <GoldOfferNote plain class="mt-2" />
                                    </div>
                                    <div v-else>
                                        <div class="flex items-baseline gap-1">
                                            <span
                                                class="text-3xl font-bold text-gray-900 dark:text-white"
                                                >{{
                                                    $t(
                                                        "license.plans.gold.price",
                                                    )
                                                }}</span
                                            >
                                            <span
                                                class="text-gray-500 dark:text-gray-400"
                                                >{{
                                                    $t(
                                                        "license.plans.gold.suffix",
                                                    )
                                                }}</span
                                            >
                                        </div>
                                        <p
                                            class="text-sm text-gray-500 dark:text-gray-400"
                                        >
                                            {{ $t("license.upgrade_desc") }}
                                        </p>
                                    </div>
                                    <button
                                        @click="
                                            goldPurchaseAvailable
                                                ? buyGold()
                                                : (showComingSoonModal = true)
                                        "
                                        :disabled="goldStarting"
                                        class="group relative flex w-full items-center justify-center gap-2 rounded-xl bg-gradient-to-r from-yellow-400 to-amber-500 px-8 py-4 text-lg font-bold text-white shadow-lg transition-all hover:scale-105 hover:shadow-xl md:w-auto"
                                        :class="{ 'shrink-0': goldOffer }"
                                    >
                                        {{ $t("license.upgrade_to_gold") }}
                                        <svg
                                            class="h-5 w-5 transition-transform group-hover:translate-x-1"
                                            fill="none"
                                            stroke="currentColor"
                                            viewBox="0 0 24 24"
                                        >
                                            <path
                                                stroke-linecap="round"
                                                stroke-linejoin="round"
                                                stroke-width="2"
                                                d="M17 8l4 4m0 0l-4 4m4-4H3"
                                            />
                                        </svg>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- GOLD Expired Warning -->
                <div
                    v-if="isGoldExpired"
                    class="mb-8 rounded-xl bg-red-50 p-6 dark:bg-red-900/20"
                >
                    <div class="flex items-center gap-4">
                        <div
                            class="flex h-12 w-12 items-center justify-center rounded-full bg-red-100 dark:bg-red-800"
                        >
                            <svg
                                class="h-6 w-6 text-red-600 dark:text-red-400"
                                fill="none"
                                stroke="currentColor"
                                viewBox="0 0 24 24"
                            >
                                <path
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    stroke-width="2"
                                    d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"
                                />
                            </svg>
                        </div>
                        <div>
                            <h3
                                class="text-lg font-semibold text-red-800 dark:text-red-200"
                            >
                                {{ $t("license.gold_expired") }}
                            </h3>
                            <p class="text-red-600 dark:text-red-400">
                                {{
                                    $t("license.gold_expired_desc", {
                                        date: formattedExpiresAt,
                                    })
                                }}
                            </p>
                        </div>
                    </div>
                    <button
                        v-if="goldPurchaseAvailable"
                        @click="buyGold()"
                        :disabled="goldStarting"
                        class="mt-4 rounded-lg bg-gradient-to-r from-yellow-400 to-amber-500 px-6 py-3 font-semibold text-white shadow-lg transition-all hover:shadow-xl"
                    >
                        {{
                            goldOffer
                                ? $t("license.first_thousand.renew")
                                : $t("license.renew_gold")
                        }}
                    </button>
                </div>

                <!-- Not activated - show plans -->
                <div v-if="!licenseActive || isGoldExpired">
                    <!-- Header -->
                    <div class="mb-10 text-center">
                        <h1
                            class="text-3xl font-bold text-gray-900 dark:text-white"
                        >
                            {{ $t("license.choose_plan") }}
                        </h1>
                        <p
                            class="mt-3 text-lg text-gray-600 dark:text-gray-400"
                        >
                            {{ $t("license.choose_plan_desc") }}
                        </p>
                    </div>

                    <!-- Messages -->
                    <div
                        v-if="successMessage"
                        class="mb-6 rounded-lg bg-green-50 p-4 text-green-700 dark:bg-green-900/30 dark:text-green-400"
                    >
                        <div class="flex items-center gap-2">
                            <svg
                                class="h-5 w-5"
                                fill="currentColor"
                                viewBox="0 0 20 20"
                            >
                                <path
                                    fill-rule="evenodd"
                                    d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z"
                                    clip-rule="evenodd"
                                />
                            </svg>
                            <span class="flex-1">{{ successMessage }}</span>
                            <button
                                v-if="goldWaiting"
                                type="button"
                                @click="cancelGold"
                                class="shrink-0 font-medium underline hover:no-underline"
                            >
                                {{ $t("license.gold_purchase_cancel") }}
                            </button>
                        </div>
                    </div>

                    <div
                        v-if="errorMessage"
                        class="mb-6 rounded-lg bg-red-50 p-4 text-red-700 dark:bg-red-900/30 dark:text-red-400"
                    >
                        <div class="flex items-center gap-2">
                            <svg
                                class="h-5 w-5"
                                fill="currentColor"
                                viewBox="0 0 20 20"
                            >
                                <path
                                    fill-rule="evenodd"
                                    d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7 4a1 1 0 11-2 0 1 1 0 012 0zm-1-9a1 1 0 00-1 1v4a1 1 0 102 0V6a1 1 0 00-1-1z"
                                    clip-rule="evenodd"
                                />
                            </svg>
                            {{ errorMessage }}
                        </div>
                    </div>

                    <!-- Polling Progress -->
                    <div v-if="isPolling" class="mb-8 mx-auto max-w-lg">
                        <div
                            class="overflow-hidden rounded-2xl bg-white shadow-xl dark:bg-gray-800 p-6"
                        >
                            <div class="flex items-center gap-4 mb-4">
                                <div
                                    class="flex h-12 w-12 items-center justify-center rounded-full bg-indigo-100 dark:bg-indigo-900/30"
                                >
                                    <svg
                                        class="h-6 w-6 text-indigo-600 dark:text-indigo-400 animate-spin"
                                        fill="none"
                                        viewBox="0 0 24 24"
                                    >
                                        <circle
                                            class="opacity-25"
                                            cx="12"
                                            cy="12"
                                            r="10"
                                            stroke="currentColor"
                                            stroke-width="4"
                                        ></circle>
                                        <path
                                            class="opacity-75"
                                            fill="currentColor"
                                            d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"
                                        ></path>
                                    </svg>
                                </div>
                                <div>
                                    <h3
                                        class="text-lg font-semibold text-gray-900 dark:text-white"
                                    >
                                        {{ $t("license.activating_license") }}
                                    </h3>
                                    <p
                                        class="text-sm text-gray-600 dark:text-gray-400"
                                    >
                                        {{
                                            pollingMessage ||
                                            $t("license.waiting_for_activation")
                                        }}
                                    </p>
                                </div>
                            </div>

                            <!-- Progress bar -->
                            <div
                                class="w-full bg-gray-200 rounded-full h-2.5 dark:bg-gray-700"
                            >
                                <div
                                    class="bg-gradient-to-r from-indigo-500 to-purple-600 h-2.5 rounded-full transition-all duration-500"
                                    :style="{ width: pollingProgress + '%' }"
                                ></div>
                            </div>
                            <p
                                class="mt-2 text-xs text-gray-500 dark:text-gray-400 text-center"
                            >
                                {{ $t("license.polling_hint") }}
                            </p>

                            <!-- Cancel button -->
                            <button
                                @click="
                                    stopPolling();
                                    showManualInput = true;
                                "
                                class="mt-4 w-full text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-300"
                            >
                                {{ $t("license.enter_manually") }}
                            </button>
                        </div>
                    </div>

                    <!-- Plan cards -->
                    <div class="mb-10 grid gap-8 md:grid-cols-2">
                        <div
                            v-for="plan in planCards"
                            :key="plan.key"
                            class="relative flex flex-col overflow-hidden rounded-2xl bg-white shadow-xl transition-all duration-300 hover:shadow-2xl dark:bg-gray-800"
                        >
                            <!-- Popular badge -->
                            <div
                                v-if="plan.popular"
                                class="absolute -right-10 top-6 rotate-45 bg-gradient-to-r from-yellow-400 to-amber-500 px-12 py-1.5 text-xs font-bold text-white shadow"
                            >
                                {{ $t("license.popular") }}
                            </div>

                            <!-- Card header -->
                            <div
                                :class="[
                                    'bg-gradient-to-r p-6 text-white',
                                    plan.color,
                                ]"
                            >
                                <div
                                    class="mb-2 inline-block rounded-full bg-white/20 px-4 py-1 text-sm font-bold backdrop-blur-sm"
                                >
                                    {{ plan.name }}
                                </div>
                                <div class="mt-4 flex flex-wrap items-baseline gap-1">
                                    <span class="text-4xl font-bold">{{
                                        plan.price
                                    }}</span>
                                    <span class="text-lg opacity-80">{{
                                        plan.priceSuffix
                                    }}</span>
                                </div>
                            </div>

                            <!-- Features list -->
                            <div class="p-6 flex flex-col flex-grow">
                                <div
                                    class="mb-5 text-sm font-medium text-gray-600 dark:text-gray-400 italic"
                                >
                                    {{ plan.description }}
                                </div>

                                <div class="flex-grow space-y-6 mb-8">
                                    <div
                                        v-for="(section, idx) in plan.sections"
                                        :key="idx"
                                    >
                                        <h4
                                            class="font-bold text-gray-900 dark:text-white mb-3 text-xs uppercase tracking-wider"
                                            :class="{
                                                'text-indigo-600 dark:text-indigo-400':
                                                    plan.key === 'SILVER',
                                                'text-amber-600 dark:text-amber-400':
                                                    plan.key === 'GOLD',
                                            }"
                                        >
                                            {{ section.title }}
                                        </h4>
                                        <ul class="space-y-3">
                                            <li
                                                v-for="item in section.items"
                                                :key="item"
                                                class="flex items-start gap-3"
                                            >
                                                <div
                                                    class="mt-0.5 flex h-4 w-4 flex-shrink-0 items-center justify-center rounded-full"
                                                    :class="
                                                        plan.key === 'GOLD'
                                                            ? 'bg-amber-100 dark:bg-amber-900/30 text-amber-600 dark:text-amber-400'
                                                            : 'bg-green-100 dark:bg-green-900/30 text-green-600 dark:text-green-400'
                                                    "
                                                >
                                                    <svg
                                                        class="h-3 w-3"
                                                        fill="none"
                                                        stroke="currentColor"
                                                        viewBox="0 0 24 24"
                                                    >
                                                        <path
                                                            stroke-linecap="round"
                                                            stroke-linejoin="round"
                                                            stroke-width="2"
                                                            d="M5 13l4 4L19 7"
                                                        />
                                                    </svg>
                                                </div>
                                                <span
                                                    class="text-sm text-gray-700 dark:text-gray-300 leading-tight"
                                                    >{{ item }}</span
                                                >
                                            </li>
                                        </ul>
                                    </div>
                                </div>

                                <div
                                    class="mt-auto mb-6 p-4 rounded-xl bg-gray-50 dark:bg-gray-700/30 border border-gray-100 dark:border-gray-700"
                                >
                                    <p
                                        v-for="(line, i) in plan.summary"
                                        :key="i"
                                        class="text-sm font-medium text-center"
                                        :class="{
                                            'mb-1': i < plan.summary.length - 1,
                                            'text-green-600 dark:text-green-400':
                                                plan.key === 'SILVER',
                                            'text-amber-600 dark:text-amber-400':
                                                plan.key === 'GOLD',
                                        }"
                                    >
                                        {{ line }}
                                    </p>
                                </div>

                                <GoldOfferNote
                                    v-if="plan.key === 'GOLD'"
                                    class="mb-6"
                                />

                                <button
                                    @click="handlePlanAction(plan)"
                                    :disabled="isLoading"
                                    :class="[
                                        'w-full rounded-xl py-4 text-lg font-semibold text-white shadow-lg transition-all hover:shadow-xl disabled:opacity-50',
                                        plan.key === 'GOLD'
                                            ? 'bg-gradient-to-r from-yellow-400 to-amber-500 hover:from-yellow-500 hover:to-amber-600'
                                            : 'bg-gradient-to-r from-slate-500 to-slate-700 hover:from-slate-600 hover:to-slate-800',
                                    ]"
                                >
                                    <span
                                        v-if="
                                            isLoading && plan.key === 'SILVER'
                                        "
                                        class="flex items-center justify-center gap-2"
                                    >
                                        <svg
                                            class="h-5 w-5 animate-spin"
                                            fill="none"
                                            viewBox="0 0 24 24"
                                        >
                                            <circle
                                                class="opacity-25"
                                                cx="12"
                                                cy="12"
                                                r="10"
                                                stroke="currentColor"
                                                stroke-width="4"
                                            ></circle>
                                            <path
                                                class="opacity-75"
                                                fill="currentColor"
                                                d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"
                                            ></path>
                                        </svg>
                                        {{ $t("license.processing") }}
                                    </span>
                                    <span v-else>{{ plan.buttonText }}</span>
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Manual license input -->
                    <div
                        v-if="showManualInput || requestSent"
                        class="mx-auto max-w-lg"
                    >
                        <div
                            class="overflow-hidden rounded-2xl bg-white shadow-xl dark:bg-gray-800"
                        >
                            <div
                                class="border-b border-gray-200 bg-gray-50 px-6 py-4 dark:border-gray-700 dark:bg-gray-700"
                            >
                                <h3
                                    class="text-lg font-semibold text-gray-900 dark:text-white"
                                >
                                    {{ $t("license.manual_activation_title") }}
                                </h3>
                                <p
                                    class="mt-1 text-sm text-gray-600 dark:text-gray-400"
                                >
                                    {{ $t("license.manual_activation_desc") }}
                                </p>
                            </div>

                            <form
                                @submit.prevent="submitActivation"
                                class="p-6"
                            >
                                <div class="mb-4">
                                    <label
                                        class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300"
                                    >
                                        {{ $t("license.license_key_label") }}
                                    </label>
                                    <textarea
                                        v-model="activateForm.license_key"
                                        required
                                        rows="3"
                                        class="w-full rounded-lg border border-gray-300 px-4 py-3 font-mono text-sm transition-colors focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/20 dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                                        :placeholder="
                                            $t(
                                                'license.license_key_placeholder',
                                            )
                                        "
                                    ></textarea>
                                    <p
                                        v-if="activateForm.errors.license_key"
                                        class="mt-2 text-sm text-red-500"
                                    >
                                        {{ activateForm.errors.license_key }}
                                    </p>
                                </div>
                                <button
                                    type="submit"
                                    :disabled="
                                        activateForm.processing ||
                                        !activateForm.license_key
                                    "
                                    class="w-full rounded-lg bg-gradient-to-r from-indigo-600 to-purple-600 px-6 py-3 font-semibold text-white shadow-lg transition-all hover:shadow-xl disabled:opacity-50"
                                >
                                    <span
                                        v-if="activateForm.processing"
                                        class="flex items-center justify-center gap-2"
                                    >
                                        <svg
                                            class="h-5 w-5 animate-spin"
                                            fill="none"
                                            viewBox="0 0 24 24"
                                        >
                                            <circle
                                                class="opacity-25"
                                                cx="12"
                                                cy="12"
                                                r="10"
                                                stroke="currentColor"
                                                stroke-width="4"
                                            ></circle>
                                            <path
                                                class="opacity-75"
                                                fill="currentColor"
                                                d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"
                                            ></path>
                                        </svg>
                                        {{ $t("license.activating") }}
                                    </span>
                                    <span v-else>{{
                                        $t("license.activate_button")
                                    }}</span>
                                </button>
                            </form>
                        </div>

                        <div class="mt-4 text-center">
                            <button
                                @click="
                                    showManualInput = false;
                                    requestSent = false;
                                    errorMessage = '';
                                "
                                class="text-sm text-gray-500 hover:text-gray-700 hover:underline dark:text-gray-400 dark:hover:text-gray-300"
                            >
                                ← {{ $t("license.back_to_plans") }}
                            </button>
                        </div>
                    </div>

                    <!-- Already have a license link -->
                    <div v-if="!showManualInput" class="mt-8 text-center">
                        <button
                            @click="showManualInput = true"
                            class="text-base text-indigo-600 hover:text-indigo-500 hover:underline dark:text-indigo-400"
                        >
                            {{ $t("license.already_have_key") }}
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Coming Soon Modal -->
        <Teleport to="body">
            <Transition name="modal">
                <div
                    v-if="showComingSoonModal"
                    class="fixed inset-0 z-50 flex items-center justify-center p-4"
                >
                    <!-- Backdrop -->
                    <div
                        class="absolute inset-0 bg-black/50 backdrop-blur-sm"
                        @click="showComingSoonModal = false"
                    ></div>

                    <!-- Modal Content -->
                    <div
                        class="relative w-full max-w-md transform overflow-hidden rounded-2xl bg-white p-8 text-center shadow-2xl dark:bg-gray-800"
                    >
                        <!-- Close button -->
                        <button
                            @click="showComingSoonModal = false"
                            class="absolute right-4 top-4 rounded-full p-1 text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-gray-700 dark:hover:text-gray-300"
                        >
                            <svg
                                class="h-5 w-5"
                                fill="none"
                                stroke="currentColor"
                                viewBox="0 0 24 24"
                            >
                                <path
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    stroke-width="2"
                                    d="M6 18L18 6M6 6l12 12"
                                />
                            </svg>
                        </button>

                        <!-- Icon -->
                        <div
                            class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-gradient-to-r from-yellow-400 to-amber-500"
                        >
                            <svg
                                class="h-8 w-8 text-white"
                                fill="none"
                                stroke="currentColor"
                                viewBox="0 0 24 24"
                            >
                                <path
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    stroke-width="2"
                                    d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"
                                />
                            </svg>
                        </div>

                        <!-- Title -->
                        <h3
                            class="mb-2 text-2xl font-bold text-gray-900 dark:text-white"
                        >
                            {{ $t("license.coming_soon") }}
                        </h3>

                        <!-- Description -->
                        <p class="mb-6 text-gray-600 dark:text-gray-400">
                            {{ $t("license.gold_coming_soon_msg") }}
                        </p>

                        <!-- Button -->
                        <button
                            @click="showComingSoonModal = false"
                            class="w-full rounded-xl bg-gradient-to-r from-yellow-400 to-amber-500 px-6 py-3 font-semibold text-white shadow-lg transition-all hover:shadow-xl"
                        >
                            {{ $t("common.ok") }}
                        </button>
                    </div>
                </div>
            </Transition>
        </Teleport>
    </AuthenticatedLayout>
</template>

<style scoped>
.modal-enter-active,
.modal-leave-active {
    transition: all 0.3s ease;
}

.modal-enter-from,
.modal-leave-to {
    opacity: 0;
}

.modal-enter-from > div:last-child,
.modal-leave-to > div:last-child {
    transform: scale(0.9);
}
</style>
