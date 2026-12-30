<script setup>
import { computed, reactive, ref, watch } from "vue";
import { useForm } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import SecondaryButton from "@/Components/SecondaryButton.vue";
import FormDialog from "@/Components/Ui/FormDialog.vue";
import Notice from "@/Components/Ui/Notice.vue";
import SecretField from "@/Components/Ui/SecretField.vue";
import SegmentedControl from "@/Components/Ui/SegmentedControl.vue";
import { errorClass, fieldClass, hintClass, labelClass } from "@/Components/Ui/fieldClass";

/**
 * Connects a Stripe account, with a key or by signing in at Stripe, or changes the name and
 * the keys of a connected one.
 *
 * A secret that is already stored gets a field only when it is to be replaced, and only an
 * open field is sent: one a password manager filled in unseen would replace a working key.
 */
const props = defineProps({
    show: { type: Boolean, required: true },
    // The connection to change, or null to add one
    connection: { type: Object, default: null },
    // Whether "Sign in with Stripe" has all it needs
    platformReady: { type: Boolean, required: true },
});

const emit = defineEmits(["close", "set-up-platform"]);

const { t } = useI18n();

// As Stripe's own dashboard names them, whatever the language of this panel
const READ_PERMISSIONS =
    "Charges and Refunds, Invoices, Subscriptions, Customers, Disputes, Checkout Sessions, PaymentIntents, Events, Balance";
const WRITE_PERMISSIONS = "Checkout Sessions, Products, Prices, Webhook Endpoints";

const form = useForm({ name: "", publishable_key: "", secret_key: "", webhook_secret: "" });
const way = ref("key");
const ways = computed(() => [
    { value: "key", label: t("stripe.way_key") },
    { value: "sign_in", label: t("stripe.way_sign_in") },
]);
// Which secrets have their field open
const open = reactive({ secret_key: false, webhook_secret: false });
// The browser is on its way to Stripe
const leaving = ref(false);

const isNew = computed(() => !props.connection);
const signsIn = computed(() => isNew.value && way.value === "sign_in");
// Stripe gave the keys of such a connection itself
const hasOwnKeys = computed(() => props.connection?.mode !== "oauth");

const clearSecrets = () => {
    form.secret_key = "";
    form.webhook_secret = "";
};

watch(
    () => props.show,
    (show) => {
        clearSecrets();
        form.clearErrors();
        leaving.value = false;
        if (!show) return;

        way.value = "key";
        form.name = props.connection?.name ?? "";
        form.publishable_key = props.connection?.publishable_key ?? "";
        open.secret_key = !props.connection?.has_secret_key;
        open.webhook_secret = !!props.connection && !props.connection.has_webhook_secret;
    },
);

watch(way, () => {
    clearSecrets();
    form.clearErrors();
});

const toggle = (field) => {
    open[field] = !open[field];
    form[field] = "";
    form.clearErrors(field);
};

const submit = () => {
    if (form.processing || leaving.value) return;

    if (signsIn.value) {
        leaving.value = true;
        window.location.href = route("settings.stripe.oauth.authorize", { name: form.name });
        return;
    }

    form.transform((data) => ({
        name: data.name,
        ...(hasOwnKeys.value ? { publishable_key: data.publishable_key } : {}),
        ...(hasOwnKeys.value && open.secret_key ? { secret_key: data.secret_key } : {}),
        ...(open.webhook_secret ? { webhook_secret: data.webhook_secret } : {}),
    }));

    const options = { preserveScroll: true, onSuccess: () => emit("close") };

    if (isNew.value) form.post(route("settings.stripe.connections.store"), options);
    else form.put(route("settings.stripe.connections.update", props.connection.id), options);
};

const linkClass =
    "text-sm font-medium text-indigo-600 hover:text-indigo-500 dark:text-indigo-400 dark:hover:text-indigo-300";
</script>

<template>
    <FormDialog
        :show="show"
        :title="isNew ? t('stripe.add_account') : t('stripe.change_account')"
        :processing="form.processing || leaving"
        :submit-label="signsIn ? t('stripe.go_to_stripe') : isNew ? t('stripe.connect') : ''"
        :processing-label="signsIn ? t('stripe.going_to_stripe') : isNew ? t('stripe.checking_key') : ''"
        :submit-disabled="signsIn && !platformReady"
        :errors="Object.values(form.errors)"
        :note="signsIn && platformReady ? t('stripe.sign_in_note') : ''"
        @close="$emit('close')"
        @submit="submit"
    >
        <div class="space-y-5">
            <SegmentedControl v-if="isNew" v-model="way" :options="ways" :label="t('stripe.way')" />

            <div>
                <label for="stripe-name" :class="labelClass">{{ t("stripe.connection_name") }}</label>
                <input
                    id="stripe-name"
                    v-model="form.name"
                    type="text"
                    required
                    maxlength="80"
                    autocomplete="off"
                    class="mt-1"
                    :class="[fieldClass, { '!border-rose-500': form.errors.name }]"
                />
                <p :class="form.errors.name ? errorClass : hintClass">
                    {{ form.errors.name || t("stripe.connection_name_help") }}
                </p>
            </div>

            <template v-if="signsIn">
                <p v-if="platformReady" class="text-sm text-slate-600 dark:text-slate-400">{{ t("stripe.sign_in_help") }}</p>
                <Notice v-else tone="info" :title="t('stripe.platform_needed_title')">
                    <p>{{ t("stripe.platform_needed") }}</p>
                    <SecondaryButton type="button" class="mt-3" @click="$emit('set-up-platform')">
                        {{ t("stripe.platform_set_up") }}
                    </SecondaryButton>
                </Notice>
            </template>

            <template v-else>
                <template v-if="hasOwnKeys">
                    <div>
                        <button
                            v-if="connection?.has_secret_key"
                            type="button"
                            :aria-expanded="open.secret_key"
                            :class="linkClass"
                            @click="toggle('secret_key')"
                        >
                            {{ open.secret_key ? t("stripe.keep_secret_key") : t("stripe.replace_secret_key") }}
                        </button>
                        <SecretField
                            v-if="open.secret_key"
                            id="stripe-secret"
                            v-model="form.secret_key"
                            :class="{ 'mt-3': connection?.has_secret_key }"
                            :label="t('stripe.secret_key')"
                            placeholder="rk_live_..."
                            :hint="t('stripe.secret_key_help')"
                            :error="form.errors.secret_key"
                        />
                    </div>

                    <div
                        v-if="open.secret_key"
                        class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-600 dark:border-slate-700/60 dark:bg-slate-900/40 dark:text-slate-400"
                    >
                        <p class="font-medium text-slate-900 dark:text-white">{{ t("stripe.restricted_key_title") }}</p>
                        <p class="mt-1">{{ t("stripe.restricted_key_text") }}</p>
                        <dl class="mt-2 space-y-2">
                            <div>
                                <dt class="font-medium text-slate-800 dark:text-slate-200">{{ t("stripe.permissions_read") }}</dt>
                                <dd lang="en">{{ READ_PERMISSIONS }}</dd>
                            </div>
                            <div>
                                <dt class="font-medium text-slate-800 dark:text-slate-200">{{ t("stripe.permissions_write") }}</dt>
                                <dd lang="en">{{ WRITE_PERMISSIONS }}</dd>
                            </div>
                        </dl>
                        <a
                            href="https://dashboard.stripe.com/apikeys"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="mt-3 inline-block"
                            :class="linkClass"
                        >
                            {{ t("stripe.open_api_keys") }}
                        </a>
                    </div>

                    <div>
                        <label for="stripe-publishable" :class="labelClass">{{ t("stripe.publishable_key") }}</label>
                        <input
                            id="stripe-publishable"
                            v-model="form.publishable_key"
                            type="text"
                            autocomplete="off"
                            spellcheck="false"
                            placeholder="pk_live_..."
                            class="mt-1 font-mono"
                            :class="[fieldClass, { '!border-rose-500': form.errors.publishable_key }]"
                        />
                        <p :class="form.errors.publishable_key ? errorClass : hintClass">
                            {{ form.errors.publishable_key || t("stripe.publishable_key_help") }}
                        </p>
                    </div>
                </template>

                <div>
                    <button
                        v-if="isNew || connection.has_webhook_secret"
                        type="button"
                        :aria-expanded="open.webhook_secret"
                        :class="linkClass"
                        @click="toggle('webhook_secret')"
                    >
                        {{
                            isNew
                                ? open.webhook_secret
                                    ? t("stripe.skip_webhook_secret")
                                    : t("stripe.enter_webhook_secret")
                                : open.webhook_secret
                                  ? t("stripe.keep_webhook_secret")
                                  : t("stripe.replace_webhook_secret")
                        }}
                    </button>
                    <p v-if="isNew && !open.webhook_secret" :class="hintClass">{{ t("stripe.webhook_secret_later") }}</p>
                    <SecretField
                        v-if="open.webhook_secret"
                        id="stripe-webhook-secret"
                        v-model="form.webhook_secret"
                        :class="{ 'mt-3': isNew || connection.has_webhook_secret }"
                        :label="t('stripe.webhook_secret')"
                        placeholder="whsec_..."
                        :hint="t('stripe.webhook_secret_help')"
                        :error="form.errors.webhook_secret"
                    />
                </div>
            </template>
        </div>
    </FormDialog>
</template>
