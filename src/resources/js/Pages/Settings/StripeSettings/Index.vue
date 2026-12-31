<script setup>
import { computed, nextTick, ref, watch } from "vue";
import { Head, useForm } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout.vue";
import PrimaryButton from "@/Components/PrimaryButton.vue";
import SecondaryButton from "@/Components/SecondaryButton.vue";
import CopyField from "@/Components/Ui/CopyField.vue";
import EmptyState from "@/Components/Ui/EmptyState.vue";
import PageHeader from "@/Components/Ui/PageHeader.vue";
import Panel from "@/Components/Ui/Panel.vue";
import SecretField from "@/Components/Ui/SecretField.vue";
import StatusPill from "@/Components/Ui/StatusPill.vue";
import Toast from "@/Components/Ui/Toast.vue";
import { errorClass, fieldClass, hintClass, labelClass } from "@/Components/Ui/fieldClass";
import { useToast } from "@/Composables/useToast";
import ConnectionCard from "./Partials/ConnectionCard.vue";
import ConnectionForm from "./Partials/ConnectionForm.vue";

const props = defineProps({
    connections: { type: Array, required: true },
    // What "Sign in with Stripe" runs on: { client_id, has_platform_secret, redirect_uri, can_manage, used_by_others }
    platform: { type: Object, required: true },
    can_create: { type: Boolean, required: true },
    webhook_events: { type: Array, required: true },
});

const { t } = useI18n();
const { toast, dismiss } = useToast({ flash: true });

const formOpen = ref(false);
// The connection being changed, or null while a new one is added
const changed = ref(null);

const openForm = (connection = null) => {
    changed.value = connection;
    formOpen.value = true;
};

// --- The platform ---

const platformReady = computed(() => !!props.platform.client_id && props.platform.has_platform_secret);
const platformOpen = ref(false);
const platformSection = ref(null);
const platformForm = useForm({ client_id: "", platform_secret_key: "" });

// The secret field is in the page only while the section is open, and nothing typed in it outlives that
watch(platformOpen, () => {
    platformForm.client_id = props.platform.client_id || "";
    platformForm.platform_secret_key = "";
    platformForm.clearErrors();
});

const setUpPlatform = async () => {
    formOpen.value = false;
    platformOpen.value = true;
    await nextTick();
    platformSection.value?.scrollIntoView({ behavior: "smooth", block: "center" });
};

const savePlatform = () =>
    platformForm.post(route("settings.stripe.platform.update"), {
        preserveScroll: true,
        onSuccess: () => (platformOpen.value = false),
    });
</script>

<template>
    <Head :title="t('stripe.settings_title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :title="t('stripe.settings_title')" :subtitle="t('stripe.settings_subtitle')">
                <PrimaryButton v-if="can_create && connections.length" type="button" @click="openForm()">
                    {{ t("stripe.add_account") }}
                </PrimaryButton>
            </PageHeader>
        </template>

        <div class="mx-auto flex max-w-3xl flex-col gap-4">
            <p v-if="!can_create" class="text-sm text-slate-600 dark:text-slate-400">{{ t("stripe.owner_only") }}</p>

            <Panel v-if="!connections.length" flush>
                <EmptyState
                    class="-mt-3 !border-t-0"
                    :title="t('stripe.no_accounts')"
                    :description="t('stripe.no_accounts_description')"
                >
                    <PrimaryButton v-if="can_create" type="button" @click="openForm()">
                        {{ t("stripe.add_account") }}
                    </PrimaryButton>
                </EmptyState>
            </Panel>

            <ConnectionCard
                v-for="connection in connections"
                :key="connection.id"
                :connection="connection"
                :webhook-events="webhook_events"
                @change="openForm(connection)"
            />

            <!-- Set up once, by those who connect accounts by signing in instead of with a key -->
            <div v-if="platform.can_manage || platform.used_by_others" ref="platformSection">
                <Panel>
                    <template #title>
                        {{ t("stripe.platform_title") }}
                        <StatusPill :tone="platformReady ? 'success' : 'neutral'">
                            {{ platformReady ? t("stripe.platform_ready") : t("stripe.platform_not_ready") }}
                        </StatusPill>
                    </template>
                    <template v-if="platform.can_manage" #actions>
                        <SecondaryButton
                            type="button"
                            :aria-expanded="platformOpen"
                            aria-controls="stripe-platform"
                            @click="platformOpen = !platformOpen"
                        >
                            {{ platformOpen ? t("common.close") : t("stripe.platform_set_up") }}
                        </SecondaryButton>
                    </template>

                    <p class="text-sm text-slate-600 dark:text-slate-400">{{ t("stripe.platform_description") }}</p>

                    <p v-if="platform.used_by_others" class="mt-3 text-sm text-slate-600 dark:text-slate-400">
                        {{ t("stripe.platform_used_by_others") }}
                    </p>
                    <form v-else-if="platformOpen" id="stripe-platform" class="mt-5 space-y-4" @submit.prevent="savePlatform">
                        <CopyField
                            :label="t('stripe.redirect_uri')"
                            :value="platform.redirect_uri"
                            :hint="t('stripe.redirect_uri_help')"
                        />
                        <div>
                            <label for="stripe-client-id" :class="labelClass">{{ t("stripe.client_id") }}</label>
                            <input
                                id="stripe-client-id"
                                v-model="platformForm.client_id"
                                type="text"
                                autocomplete="off"
                                spellcheck="false"
                                placeholder="ca_..."
                                class="mt-1 font-mono"
                                :class="[fieldClass, { '!border-rose-500': platformForm.errors.client_id }]"
                            />
                            <p :class="platformForm.errors.client_id ? errorClass : hintClass">
                                {{ platformForm.errors.client_id || t("stripe.client_id_help") }}
                            </p>
                        </div>
                        <SecretField
                            id="stripe-platform-secret"
                            v-model="platformForm.platform_secret_key"
                            :label="t('stripe.platform_secret_key')"
                            :placeholder="platform.has_platform_secret ? t('stripe.secret_saved') : 'sk_live_...'"
                            :hint="t('stripe.platform_secret_key_help')"
                            :error="platformForm.errors.platform_secret_key"
                        />
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <a
                                href="https://dashboard.stripe.com/settings/connect"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="text-sm font-semibold text-indigo-600 hover:text-indigo-500 dark:text-indigo-400 dark:hover:text-indigo-300"
                            >
                                {{ t("stripe.open_connect_settings") }}
                            </a>
                            <PrimaryButton type="submit" class="ml-auto" :disabled="platformForm.processing">
                                {{ platformForm.processing ? t("common.saving") : t("common.save") }}
                            </PrimaryButton>
                        </div>
                    </form>
                </Panel>
            </div>
        </div>

        <ConnectionForm
            :show="formOpen"
            :connection="changed"
            :platform-ready="platformReady"
            @close="formOpen = false"
            @set-up-platform="setUpPlatform"
        />

        <Toast :toast="toast" @close="dismiss" />
    </AuthenticatedLayout>
</template>
