<script setup>
import { computed, nextTick, reactive, ref, watch } from "vue";
import { router, useForm } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import ConfirmModal from "@/Components/ConfirmModal.vue";
import SecondaryButton from "@/Components/SecondaryButton.vue";
import CopyField from "@/Components/Ui/CopyField.vue";
import FormDialog from "@/Components/Ui/FormDialog.vue";
import Notice from "@/Components/Ui/Notice.vue";
import CodeBlock from "@/Components/Ui/CodeBlock.vue";
import Panel from "@/Components/Ui/Panel.vue";
import SecretField from "@/Components/Ui/SecretField.vue";
import StatusPill from "@/Components/Ui/StatusPill.vue";
import { errorClass, fieldClass, labelClass, linkClass } from "@/Components/Ui/fieldClass";
import ConnectionJournal from "./ConnectionJournal.vue";

/**
 * One connected Stripe account: what it is, whether it agrees with Stripe, where its events
 * go, what was imported, its journal, and what its owner can do with it. A team member sees
 * the facts only.
 */
const props = defineProps({
    connection: { type: Object, required: true },
    // The event types a delivery set up by hand has to send
    webhookEvents: { type: Array, required: true },
});

defineEmits(["change"]);

const { t, locale } = useI18n();

const state = computed(() => {
    if (!props.connection.has_secret_key) return { tone: "danger", label: t("stripe.state_no_key") };
    if (!props.connection.has_webhook_secret) return { tone: "warning", label: t("stripe.state_no_events") };

    return { tone: "success", label: t("stripe.state_connected") };
});

const addedOn = computed(() => new Date(props.connection.created_at).toLocaleDateString(locale.value));

const newWebhookUrl = computed(
    () => `https://dashboard.stripe.com/${props.connection.livemode ? "" : "test/"}webhooks/create`,
);

// --- Status ---

const day = (iso) => new Date(iso).toLocaleDateString(locale.value, { dateStyle: "long" });

/** "4 minutes ago", "today" or "3 days ago", in the language of the page. */
const ago = (iso) => {
    const then = new Date(iso);
    const seconds = Math.max(0, (Date.now() - then) / 1000);
    const words = new Intl.RelativeTimeFormat(locale.value, { numeric: "auto" });

    if (seconds < 3600) return words.format(-Math.floor(seconds / 60), "minute");
    if (then.toDateString() === new Date().toDateString()) return words.format(0, "day");
    if (seconds < 86400) return words.format(-Math.floor(seconds / 3600), "hour");

    const midnight = (date) => new Date(date).setHours(0, 0, 0, 0);

    return words.format(-Math.round((midnight(new Date()) - midnight(then)) / 86400000), "day");
};

const lastEvent = computed(() =>
    props.connection.last_event_at
        ? t("stripe.status_last_event", { when: ago(props.connection.last_event_at) })
        : t("stripe.status_no_events"),
);

const reconciliation = computed(() => props.connection.reconciliation);

const period = computed(() => {
    const { from, to } = reconciliation.value;
    if (!from || !to) return "";

    return new Intl.DateTimeFormat(locale.value, { day: "numeric", month: "long" }).formatRange(
        new Date(from),
        new Date(to),
    );
});

// An error comes first: a check that did not finish says nothing about agreement
const verdict = computed(() => {
    const check = reconciliation.value;

    if (check.error) {
        return {
            tone: "danger",
            text: check.failed_at
                ? t("stripe.check_unfinished", { when: ago(check.failed_at) })
                : t("stripe.check_unfinished_undated"),
        };
    }
    if (!check.at || check.differences === null) return { tone: "none", text: t("stripe.check_never") };

    const values = { period: period.value, when: ago(check.at) };
    if (check.differences) return { tone: "warning", text: t("stripe.check_differs", values) };

    return Object.keys(check.currencies).length
        ? { tone: "none", text: t("stripe.check_agrees", values) }
        : { tone: "none", text: t("stripe.check_nothing", values) };
});

// Stripe's smallest unit is not the same everywhere (https://docs.stripe.com/currencies)
const NO_DECIMALS = ["BIF", "CLP", "DJF", "GNF", "JPY", "KMF", "KRW", "MGA", "PYG", "RWF", "VND", "VUV", "XAF", "XOF", "XPF"];
const THREE_DECIMALS = ["BHD", "JOD", "KWD", "OMR", "TND"];

const money = (amount, currency) => {
    const digits = NO_DECIMALS.includes(currency) ? 0 : THREE_DECIMALS.includes(currency) ? 3 : 2;

    return new Intl.NumberFormat(locale.value, {
        style: "currency",
        currency,
        minimumFractionDigits: digits,
        maximumFractionDigits: digits,
    }).format(amount / 10 ** digits);
};

const differences = computed(() =>
    Object.entries(reconciliation.value.currencies)
        .filter(([, sums]) => sums.stripe_paid !== sums.netsendo_paid || sums.stripe_refunded !== sums.netsendo_refunded)
        .map(([currency, sums]) => ({
            currency,
            paid: t("stripe.difference_paid", {
                stripe: money(sums.stripe_paid, currency),
                netsendo: money(sums.netsendo_paid, currency),
            }),
            refunded: t("stripe.difference_refunded", {
                stripe: money(sums.stripe_refunded, currency),
                netsendo: money(sums.netsendo_refunded, currency),
            }),
        })),
);

// The errors a key or a sign-in can be the cause of
const ACCESS_ERRORS = ["PermissionException", "AuthenticationException", "StripeConnectionUnusable"];

// What to do after something could not be read; only the owner is told how
const advice = (error) => {
    if (!props.connection.can_manage) return t("stripe.failed_hint_owner");
    if (error === "StripeAccountConnectedTwice") return t("stripe.failed_hint_twice");
    if (!ACCESS_ERRORS.includes(error)) return t("stripe.failed_try_again");

    return props.connection.mode === "oauth" ? t("stripe.failed_hint_sign_in") : t("stripe.failed_hint_key");
};

// The plain words for the error, when there are any, then the advice
const failureHint = ({ error, error_label: label }) => (label ? `${label}. ${advice(error)}` : advice(error));

// --- Event delivery, history and the check with Stripe ---

const eventsSetup = computed(() => props.connection.events_setup);
const signsIn = computed(() => props.connection.mode === "oauth");

// The manual steps of a delivery NetSendo made stay folded away
const byHand = ref(false);
const showManual = computed(() => eventsSetup.value.state !== "ready" || byHand.value);

const offersSetup = computed(
    () => !signsIn.value && (eventsSetup.value.state !== "ready" || !eventsSetup.value.api_version_current),
);

// The actions that are under way, each with its own flag
const starting = reactive({});

const start = (action) => {
    starting[action] = true;
    router.post(
        route(`settings.stripe.connections.${action}`, props.connection.id),
        {},
        { preserveScroll: true, onFinish: () => (starting[action] = false) },
    );
};

const secretForm = useForm({ name: "", webhook_secret: "" });

const saveSecret = () => {
    secretForm.name = props.connection.name;
    secretForm.put(route("settings.stripe.connections.update", props.connection.id), {
        preserveScroll: true,
        onSuccess: () => {
            secretForm.reset();
            byHand.value = false;
        },
    });
};

// --- Check of the key ---

const checking = ref(false);
// { success, message } of the last check
const result = ref(null);

// The page is being reloaded because of the check itself
let learning = false;

// A changed connection makes the last result out of date
watch(
    () => props.connection.updated_at,
    () => {
        if (!learning) result.value = null;
    },
);

const learnAccount = () => {
    learning = true;
    router.reload({
        only: ["connections"],
        onFinish: async () => {
            await nextTick();
            learning = false;
        },
    });
};

const check = async () => {
    checking.value = true;
    result.value = null;

    try {
        const { data } = await window.axios.post(route("settings.stripe.connections.test", props.connection.id));
        result.value = data;
        // The check may have learned which Stripe account this is
        if (!props.connection.stripe_account_id) learnAccount();
    } catch (error) {
        result.value = {
            success: false,
            message: (error.response?.status === 422 && error.response.data?.message) || t("stripe.check_failed"),
        };
    } finally {
        checking.value = false;
    }
};

// --- Hand over ---

const handingOver = ref(false);
const handOverForm = useForm({ email: "" });

const openHandOver = () => {
    handOverForm.reset();
    handOverForm.clearErrors();
    handingOver.value = true;
};

const handOver = () =>
    handOverForm.post(route("settings.stripe.connections.owner", props.connection.id), {
        preserveScroll: true,
        onSuccess: () => (handingOver.value = false),
    });

// --- Disconnect ---

const confirming = ref(false);
const disconnecting = ref(false);

const disconnect = () => {
    disconnecting.value = true;
    router.delete(route("settings.stripe.connections.destroy", props.connection.id), {
        preserveScroll: true,
        onFinish: () => {
            disconnecting.value = false;
            confirming.value = false;
        },
    });
};
</script>

<template>
    <Panel>
        <template #title>
            <span class="flex min-w-0 flex-wrap items-center gap-2">
                <span class="min-w-0 break-words">{{ connection.name }}</span>
                <StatusPill :tone="connection.livemode ? 'info' : 'neutral'">
                    {{ connection.livemode ? "Live" : "Test" }}
                </StatusPill>
                <StatusPill :tone="state.tone">{{ state.label }}</StatusPill>
            </span>
        </template>

        <div class="mb-5 space-y-2 border-b border-slate-200 pb-5 text-sm dark:border-slate-700/60">
            <p class="text-slate-700 dark:text-slate-300">
                {{ lastEvent }}
                <span aria-hidden="true" class="mx-1">·</span>
                <span
                    :class="{
                        'font-medium text-rose-700 dark:text-rose-300': verdict.tone === 'danger',
                        'font-medium text-amber-800 dark:text-amber-200': verdict.tone === 'warning',
                    }"
                    >{{ verdict.text }}</span
                >
            </p>

            <template v-if="reconciliation.error">
                <p v-if="reconciliation.at" class="text-slate-600 dark:text-slate-400">
                    {{ t("stripe.check_last_finished", { when: ago(reconciliation.at) }) }}
                </p>
                <p class="text-slate-600 dark:text-slate-400">{{ failureHint(reconciliation) }}</p>
                <p class="break-all text-xs text-slate-500 dark:text-slate-400">
                    {{ t("stripe.technical_detail", { error: reconciliation.error }) }}
                </p>
            </template>

            <ul v-if="differences.length" class="space-y-1.5 text-slate-700 dark:text-slate-300">
                <li v-for="difference in differences" :key="difference.currency" class="tabular-nums">
                    <span class="font-medium text-slate-900 dark:text-white">{{ difference.currency }}</span>
                    <span class="block">{{ difference.paid }}</span>
                    <span class="block">{{ difference.refunded }}</span>
                </li>
            </ul>

            <p v-if="reconciliation.added" class="text-slate-600 dark:text-slate-400">
                {{ t("stripe.check_added", { count: reconciliation.added }) }}
            </p>
            <p v-if="!reconciliation.error && reconciliation.differences !== null" class="text-xs text-slate-500 dark:text-slate-400">
                {{ t("stripe.check_disputes") }}
            </p>

            <SecondaryButton
                v-if="connection.can_manage"
                type="button"
                :disabled="starting.reconcile"
                @click="start('reconcile')"
            >
                {{ t("stripe.check_now") }}
            </SecondaryButton>
        </div>

        <dl class="grid gap-x-6 gap-y-4 text-sm sm:grid-cols-2">
            <div class="min-w-0">
                <dt class="text-slate-600 dark:text-slate-400">{{ t("stripe.stripe_account_id") }}</dt>
                <dd
                    v-if="connection.stripe_account_id"
                    class="mt-0.5 break-all font-mono text-xs leading-5 text-slate-900 dark:text-white"
                >
                    {{ connection.stripe_account_id }}
                </dd>
                <dd v-else class="mt-0.5 text-slate-900 dark:text-white">{{ t("stripe.account_unknown") }}</dd>
            </div>
            <div class="min-w-0">
                <dt class="text-slate-600 dark:text-slate-400">{{ t("stripe.way") }}</dt>
                <dd class="mt-0.5 text-slate-900 dark:text-white">
                    {{ connection.mode === "oauth" ? t("stripe.way_sign_in") : t("stripe.way_key") }}
                </dd>
            </div>
            <div class="min-w-0">
                <dt class="text-slate-600 dark:text-slate-400">{{ t("stripe.added_on") }}</dt>
                <dd class="mt-0.5 text-slate-900 dark:text-white">{{ addedOn }}</dd>
            </div>
            <div class="min-w-0">
                <dt class="text-slate-600 dark:text-slate-400">{{ t("stripe.payments_go_to") }}</dt>
                <dd class="mt-0.5 break-words text-slate-900 dark:text-white">{{ connection.owner_name }}</dd>
                <dd v-if="connection.can_manage" class="mt-1">
                    <button
                        type="button"
                        class="text-sm"
                        :class="linkClass"
                        @click="openHandOver"
                    >
                        {{ t("stripe.hand_over") }}
                    </button>
                </dd>
            </div>
            <div class="min-w-0">
                <dt class="text-slate-600 dark:text-slate-400">{{ t("stripe.products") }}</dt>
                <dd class="mt-0.5 tabular-nums text-slate-900 dark:text-white">{{ connection.products_count }}</dd>
            </div>
        </dl>

        <div class="mt-5 space-y-3 border-t border-slate-200 pt-5 text-sm dark:border-slate-700/60">
            <h3 class="font-semibold text-slate-900 dark:text-white">{{ t("stripe.events_title") }}</h3>
            <p class="text-slate-600 dark:text-slate-400">{{ t(`stripe.events_state_${eventsSetup.state}`) }}</p>
            <p
                v-if="eventsSetup.state === 'ready' && !eventsSetup.api_version_current"
                class="text-slate-600 dark:text-slate-400"
            >
                {{ t("stripe.events_outdated") }}
                <template v-if="connection.can_manage">{{ t("stripe.events_outdated_fix") }}</template>
            </p>
            <p
                v-if="eventsSetup.state === 'ready' && connection.has_legacy_delivery"
                class="text-slate-600 dark:text-slate-400"
            >
                {{ t("stripe.events_old_removable") }}
            </p>

            <template v-if="connection.can_manage">
                <div v-if="offersSetup">
                    <p v-if="eventsSetup.state === 'manual'" class="mb-3 text-slate-600 dark:text-slate-400">
                        {{ t("stripe.events_manual_may_lack") }}
                    </p>
                    <SecondaryButton type="button" :disabled="starting['events-setup']" @click="start('events-setup')">
                        {{ t("stripe.events_set_up") }}
                    </SecondaryButton>
                    <p v-if="eventsSetup.state === 'manual'" class="mt-1 text-xs text-slate-600 dark:text-slate-400">
                        {{ t("stripe.events_replaces") }}
                    </p>
                </div>

                <button
                    v-if="eventsSetup.state === 'ready'"
                    type="button"
                    :class="linkClass"
                    :aria-expanded="byHand"
                    @click="byHand = !byHand"
                >
                    {{ byHand ? t("stripe.events_by_hand_hide") : t("stripe.events_by_hand") }}
                </button>

                <div v-if="showManual" class="space-y-4">
                    <CopyField
                        :label="t('stripe.webhook_url')"
                        :value="connection.webhook_url"
                        :hint="t('stripe.webhook_url_help')"
                    />

                    <div class="text-slate-600 dark:text-slate-400">
                        <p class="font-medium text-slate-900 dark:text-white">{{ t("stripe.webhook_setup_title") }}</p>
                        <ol class="mt-1 list-decimal space-y-1 pl-5">
                            <li>
                                <a :href="newWebhookUrl" target="_blank" rel="noopener noreferrer" :class="linkClass">{{
                                    t("stripe.webhook_open_stripe")
                                }}</a>
                            </li>
                            <li>{{ t("stripe.webhook_setup_step_events") }}</li>
                            <li>{{ t("stripe.webhook_setup_step_secret") }}</li>
                        </ol>
                        <CodeBlock class="mt-2" :code="webhookEvents.join('\n')" />
                    </div>

                    <form class="space-y-3" @submit.prevent="saveSecret">
                        <p v-if="eventsSetup.state === 'ready'" class="text-slate-600 dark:text-slate-400">
                            {{ t("stripe.events_secret_takes_over") }}
                        </p>
                        <SecretField
                            :id="`stripe-webhook-secret-${connection.id}`"
                            v-model="secretForm.webhook_secret"
                            :label="t('stripe.webhook_secret')"
                            :placeholder="connection.has_webhook_secret ? t('stripe.secret_saved') : 'whsec_...'"
                            :hint="t('stripe.webhook_secret_help')"
                            :error="secretForm.errors.webhook_secret"
                        />
                        <SecondaryButton type="submit" :disabled="secretForm.processing || !secretForm.webhook_secret">
                            {{ t("stripe.secret_save") }}
                        </SecondaryButton>
                    </form>
                </div>

                <CopyField
                    v-if="connection.answers_legacy_url && eventsSetup.state !== 'ready'"
                    :label="t('stripe.legacy_webhook_url')"
                    :value="connection.legacy_webhook_url"
                    :hint="t('stripe.legacy_webhook_url_help')"
                />
            </template>
        </div>

        <div class="mt-5 space-y-3 border-t border-slate-200 pt-5 text-sm dark:border-slate-700/60">
            <h3 class="font-semibold text-slate-900 dark:text-white">{{ t("stripe.history_title") }}</h3>
            <p
                :class="
                    connection.history.state === 'failed'
                        ? 'font-medium text-rose-700 dark:text-rose-300'
                        : 'text-slate-600 dark:text-slate-400'
                "
            >
                <template v-if="connection.history.state === 'done'">
                    {{ t("stripe.history_state_done", { from: day(connection.history.from), date: day(connection.history.done_at) }) }}
                </template>
                <template v-else-if="connection.history.state === 'running'">
                    {{ t("stripe.history_state_running", { from: day(connection.history.from) }) }}
                </template>
                <template v-else-if="connection.history.state === 'failed'">{{ t("stripe.history_state_failed") }}</template>
                <template v-else>{{ t("stripe.history_state_none") }}</template>
            </p>
            <template v-if="connection.history.state === 'failed'">
                <p class="text-slate-600 dark:text-slate-400">{{ failureHint(connection.history) }}</p>
                <p v-if="connection.history.error" class="break-all text-xs text-slate-500 dark:text-slate-400">
                    {{ t("stripe.technical_detail", { error: connection.history.error }) }}
                </p>
            </template>
            <p
                v-if="connection.can_manage && connection.history.state === 'running'"
                class="text-slate-600 dark:text-slate-400"
            >
                {{ t("stripe.history_restart_hint") }}
            </p>
            <SecondaryButton
                v-if="connection.can_manage && connection.history.state !== 'done'"
                type="button"
                :disabled="starting.history"
                @click="start('history')"
            >
                {{ connection.history.state ? t("stripe.history_continue") : t("stripe.history_import") }}
            </SecondaryButton>
        </div>

        <ConnectionJournal
            class="mt-5 border-t border-slate-200 pt-5 dark:border-slate-700/60"
            :connection-id="connection.id"
        />

        <template v-if="connection.can_manage">
            <Notice v-if="result" class="mt-5" :tone="result.success ? 'success' : 'danger'">{{ result.message }}</Notice>

            <div class="mt-5 flex flex-wrap items-center gap-3 border-t border-slate-200 pt-5 dark:border-slate-700/60">
                <SecondaryButton type="button" :disabled="checking" @click="check">
                    {{ checking ? t("common.testing") : t("stripe.check") }}
                </SecondaryButton>
                <SecondaryButton type="button" @click="$emit('change')">{{ t("common.change") }}</SecondaryButton>
                <SecondaryButton type="button" class="!text-rose-700 dark:!text-rose-300" @click="confirming = true">
                    {{ t("stripe.disconnect") }}
                </SecondaryButton>
            </div>

            <FormDialog
                :show="handingOver"
                :title="t('stripe.hand_over')"
                :processing="handOverForm.processing"
                :submit-label="t('stripe.hand_over_submit')"
                @close="handingOver = false"
                @submit="handOver"
            >
                <p class="text-sm text-slate-600 dark:text-slate-400">
                    {{ t("stripe.hand_over_text", { name: connection.name }) }}
                </p>
                <label :for="`stripe-owner-${connection.id}`" class="mt-4" :class="labelClass">
                    {{ t("stripe.hand_over_email") }}
                </label>
                <input
                    :id="`stripe-owner-${connection.id}`"
                    v-model="handOverForm.email"
                    type="email"
                    required
                    autocomplete="off"
                    class="mt-1"
                    :class="[fieldClass, { '!border-rose-500': handOverForm.errors.email }]"
                />
                <p v-if="handOverForm.errors.email" :class="errorClass">{{ handOverForm.errors.email }}</p>
            </FormDialog>

            <ConfirmModal
                :show="confirming"
                type="danger"
                :title="t('stripe.disconnect_title')"
                :message="t('stripe.disconnect_text')"
                :confirm-text="t('stripe.disconnect')"
                :processing="disconnecting"
                @close="confirming = false"
                @confirm="disconnect"
            >
                {{ connection.name }}
            </ConfirmModal>
        </template>
    </Panel>
</template>
