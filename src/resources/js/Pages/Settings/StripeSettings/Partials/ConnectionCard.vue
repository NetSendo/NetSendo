<script setup>
import { computed, nextTick, ref, watch } from "vue";
import { router, useForm } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import ConfirmModal from "@/Components/ConfirmModal.vue";
import SecondaryButton from "@/Components/SecondaryButton.vue";
import CopyField from "@/Components/Ui/CopyField.vue";
import FormDialog from "@/Components/Ui/FormDialog.vue";
import Notice from "@/Components/Ui/Notice.vue";
import Panel from "@/Components/Ui/Panel.vue";
import StatusPill from "@/Components/Ui/StatusPill.vue";
import { errorClass, fieldClass, labelClass } from "@/Components/Ui/fieldClass";

/**
 * One connected Stripe account: what it is, where its events go, and what its owner can do
 * with it. A team member sees the facts only.
 */
const props = defineProps({
    connection: { type: Object, required: true },
});

defineEmits(["change"]);

const { t, locale } = useI18n();

const WEBHOOK_EVENTS = ["checkout.session.completed", "charge.refunded", "payment_intent.succeeded"];

const state = computed(() => {
    if (!props.connection.has_secret_key) return { tone: "danger", label: t("stripe.state_no_key") };
    if (!props.connection.has_webhook_secret) return { tone: "warning", label: t("stripe.state_no_events") };

    return { tone: "success", label: t("stripe.state_connected") };
});

const addedOn = computed(() => new Date(props.connection.created_at).toLocaleDateString(locale.value));

const newWebhookUrl = computed(
    () => `https://dashboard.stripe.com/${props.connection.livemode ? "" : "test/"}webhooks/create`,
);

// --- Check ---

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
                        class="text-sm font-medium text-indigo-600 hover:text-indigo-500 dark:text-indigo-400 dark:hover:text-indigo-300"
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

        <template v-if="connection.can_manage">
            <div class="mt-5 space-y-4 border-t border-slate-200 pt-5 dark:border-slate-700/60">
                <CopyField
                    :label="t('stripe.webhook_url')"
                    :value="connection.webhook_url"
                    :hint="t('stripe.webhook_url_help')"
                />

                <div v-if="!connection.has_webhook_secret" class="text-sm text-slate-600 dark:text-slate-400">
                    <p class="font-medium text-slate-900 dark:text-white">{{ t("stripe.webhook_setup_title") }}</p>
                    <ol class="mt-1 list-decimal space-y-1 pl-5">
                        <li>
                            <a
                                :href="newWebhookUrl"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="font-medium text-indigo-600 hover:text-indigo-500 dark:text-indigo-400 dark:hover:text-indigo-300"
                                >{{ t("stripe.webhook_open_stripe") }}</a
                            >
                        </li>
                        <li>{{ t("stripe.webhook_setup_step_events") }}</li>
                        <li>{{ t("stripe.webhook_setup_step_secret") }}</li>
                    </ol>
                    <ul class="mt-2 flex flex-wrap gap-1.5">
                        <li
                            v-for="event in WEBHOOK_EVENTS"
                            :key="event"
                            class="break-all rounded-lg bg-slate-100 px-2 py-1 font-mono text-xs text-slate-900 dark:bg-slate-700/60 dark:text-slate-100"
                        >
                            {{ event }}
                        </li>
                    </ul>
                </div>

                <CopyField
                    v-if="connection.answers_legacy_url"
                    :label="t('stripe.legacy_webhook_url')"
                    :value="connection.legacy_webhook_url"
                    :hint="t('stripe.legacy_webhook_url_help')"
                />
            </div>

            <Notice v-if="result" class="mt-4" :tone="result.success ? 'success' : 'danger'">{{ result.message }}</Notice>

            <div class="mt-5 flex flex-wrap items-center gap-3">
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
