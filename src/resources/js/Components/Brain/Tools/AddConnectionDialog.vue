<script setup>
import { computed, nextTick, reactive, ref, watch } from "vue";
import { useI18n } from "vue-i18n";
import CopyField from "@/Components/Ui/CopyField.vue";
import FormDialog from "@/Components/Ui/FormDialog.vue";
import Notice from "@/Components/Ui/Notice.vue";
import SecretField from "@/Components/Ui/SecretField.vue";
import { errorClass, fieldClass, hintClass, labelClass } from "@/Components/Ui/fieldClass";
import { ASKS_FOR, ask, openLoginPage } from "./requests";

/**
 * Signing in to a tool server. A new connection takes two steps: the address, then what the
 * server asks for (its login page, a pasted token, or nothing). With `connection` it signs in
 * to that one again and starts at the second step.
 *
 * Permissions are chosen on the server's own login page. Its list is offered here only as an
 * extra, closed until asked for: asking for fewer from the start, for a server whose page
 * gives no choice.
 *
 * Names, hosts and permissions come from the server: they are only ever printed as text.
 */
const props = defineProps({
    show: { type: Boolean, required: true },
    // The connection to sign in to again, or null to add a new one
    connection: { type: Object, default: null },
    // { message, reason }: why a login that was started without this dialog was refused
    refusal: { type: Object, default: null },
    callbackUrl: { type: String, required: true },
    // For a new connection: the address the first step starts with (a server the panel knows)
    address: { type: String, default: "" },
});

/**
 * connected  the server let us in without its login page; carries its answer: { connection, warning }
 * changed    an attempt ended in another way, and the stored connections may have changed
 */
const emit = defineEmits(["close", "connected", "changed"]);

const { t } = useI18n();

const linkClass =
    "text-sm font-medium text-indigo-600 hover:text-indigo-500 dark:text-indigo-400 dark:hover:text-indigo-300";

const blank = () => ({ url: "", scopes: [], token: "", clientId: "", clientSecret: "" });

const form = reactive(blank());
// What the server said about itself in the first step
const found = ref(null);
// Set when a refused login shows that the server wants another way of signing in than was known
const wanted = ref(null);
const ownClient = ref(false);
// Whether the list of permissions to ask for is open
const limitScopes = ref(false);
const processing = ref(false);
const errors = ref({});
const failure = ref("");
const body = ref(null);

// How to sign in; null while the address has not been checked
const auth = computed(() => {
    if (wanted.value) return wanted.value;
    if (!props.connection) return found.value?.auth ?? null;

    return props.connection.auth === "oauth" ? "oauth" : "token";
});

// What the first step said about the login page; nothing when the server asked for a token then
const loginPage = computed(() => (found.value?.auth === "oauth" ? found.value : null));

const title = computed(() => {
    if (!props.connection) return t("brain.tools.add.title");

    return props.connection.status === "pending"
        ? t("brain.tools.actions.finish_login")
        : t("brain.tools.actions.connect_again");
});

const server = computed(() =>
    props.connection
        ? { name: props.connection.name, host: props.connection.host }
        : { name: found.value?.server_name || found.value?.host, host: found.value?.host },
);

const focusFirst = async (selector) => {
    await nextTick();
    body.value?.querySelector(selector)?.focus();
};

const askFor = (reason) => {
    if (!ASKS_FOR[reason]) return;

    wanted.value = ASKS_FOR[reason];
    ownClient.value = wanted.value === "oauth";
    focusFirst(ownClient.value ? "#tool-server-client-id" : "#tool-server-token");
};

// Raised by every request, by closing and by another connection: an answer to an older one is not acted on
let attempt = 0;

watch(
    [() => props.show, () => props.connection?.id],
    ([show]) => {
        attempt++;
        processing.value = false;
        // Nothing that was pasted stays in memory once the dialog is closed, or is sent to another server
        Object.assign(form, blank());
        if (!show) return;

        if (!props.connection) form.url = props.address;

        found.value = null;
        wanted.value = null;
        ownClient.value = false;
        limitScopes.value = false;
        errors.value = {};
        failure.value = props.refusal?.message ?? "";
        focusFirst("input");
        askFor(props.refusal?.reason);
    },
);

/** The answer to a request, or null when it was refused or the dialog has been closed since. */
const send = async (path, data) => {
    const mine = ++attempt;
    processing.value = true;
    errors.value = {};
    failure.value = "";

    const result = await ask(window.axios.post(path, data), t);

    if (mine !== attempt) return null;

    processing.value = false;

    if (result.failure) {
        errors.value = result.failure.fields;
        if (errors.value.scopes) limitScopes.value = true;
        failure.value = result.failure.message;
        focusFirst("[aria-invalid=true]");
        askFor(result.failure.reason);
    }

    return result.answer;
};

const check = async () => {
    const answer = await send("/brain/tools/probe", { url: form.url });

    // Nothing is stored yet, but the licence may be what has just ended
    if (answer === null) return emit("changed");

    found.value = answer;
    ownClient.value = found.value.auth === "oauth" && !found.value.can_register;
    focusFirst(found.value.auth === "token" ? "input" : "[data-server]");
};

// A closed section holds nothing: what was typed there, or put there by a password manager, is gone
watch(ownClient, (open) => {
    if (open) return;

    form.clientId = "";
    form.clientSecret = "";
});

// The same for the permissions: a closed list asks for none, and the server's page decides
watch(limitScopes, (open) => {
    if (!open) form.scopes = [];
});

const credentials = () => {
    if (auth.value === "token") return { token: form.token };
    // A client of the owner's is sent only while its section is open and so can be seen
    if (auth.value === "oauth" && ownClient.value) return { client_id: form.clientId, client_secret: form.clientSecret };

    return {};
};

const connect = async () => {
    const answer = props.connection
        // Without `scopes` the server is asked for the permissions ticked the last time
        ? await send(`/brain/tools/connections/${props.connection.id}/reconnect`, credentials())
        : await send("/brain/tools/connections", {
              url: form.url,
              scopes: auth.value === "oauth" && limitScopes.value ? form.scopes : [],
              ...credentials(),
          });

    if (answer === null) return emit("changed");
    if (!answer.authorize_url) return emit("connected", answer);

    form.clientSecret = "";
    // Stays on while the browser is leaving, so that a second click does not start another login
    processing.value = openLoginPage(answer.authorize_url);

    if (!processing.value) {
        failure.value = t("brain.tools.failures.login_address");
        emit("changed");
    }
};

const submit = () => {
    if (processing.value) return;

    return auth.value === null ? check() : connect();
};

const changeAddress = () => {
    found.value = null;
    wanted.value = null;
    errors.value = {};
    failure.value = "";
    limitScopes.value = false;
    form.scopes = [];
    form.token = "";
    form.clientId = "";
    form.clientSecret = "";
    focusFirst("input");
};
</script>

<template>
    <FormDialog
        :show="show"
        :title="title"
        :processing="processing"
        :submit-label="auth === null ? t('brain.tools.add.check') : t('brain.tools.actions.connect')"
        :processing-label="auth === null ? t('common.checking') : t('brain.tools.actions.connecting')"
        :errors="auth === null ? [] : Object.values(errors)"
        :toast="failure ? { message: failure, success: false } : null"
        :note="auth === 'oauth' ? t('brain.tools.add.leave_note') : ''"
        @close="$emit('close')"
        @submit="submit"
    >
        <div ref="body" class="space-y-5">
            <!-- Step 1: where the server is -->
            <div v-if="auth === null">
                <label for="tool-server-url" :class="labelClass">{{ t("brain.tools.add.url_label") }}</label>
                <input
                    id="tool-server-url"
                    v-model="form.url"
                    type="text"
                    inputmode="url"
                    autocomplete="off"
                    autocapitalize="off"
                    spellcheck="false"
                    required
                    placeholder="https://example.com/mcp"
                    :aria-invalid="!!errors.url"
                    aria-describedby="tool-server-url-help"
                    class="mt-1"
                    :class="[fieldClass, { '!border-rose-500': errors.url }]"
                />
                <p id="tool-server-url-help" :class="errors.url ? errorClass : hintClass">
                    {{ errors.url || t("brain.tools.add.url_hint") }}
                </p>
            </div>

            <!-- Step 2: what the server asks for -->
            <template v-else>
                <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1">
                    <div data-server tabindex="-1" class="min-w-0 focus:outline-none">
                        <p class="break-words text-sm font-semibold text-slate-900 dark:text-white">{{ server.name }}</p>
                        <p v-if="server.host !== server.name" class="break-all text-sm text-slate-600 dark:text-slate-400">
                            {{ server.host }}
                        </p>
                    </div>
                    <button v-if="!connection" type="button" :disabled="processing" :class="linkClass" @click="changeAddress">
                        {{ t("brain.tools.add.change_address") }}
                    </button>
                </div>

                <template v-if="auth === 'oauth'">
                    <Notice v-if="loginPage && !loginPage.can_register" tone="warning" :title="t('brain.tools.add.manual_title')">
                        {{ t("brain.tools.add.manual_text") }}
                    </Notice>

                    <p v-if="loginPage" class="text-sm text-slate-600 dark:text-slate-400">
                        {{ t(loginPage.scopes.length ? "brain.tools.add.scopes_on_server" : "brain.tools.add.scopes_none") }}
                    </p>

                    <div v-if="loginPage?.scopes.length">
                        <button
                            type="button"
                            :aria-expanded="limitScopes"
                            aria-controls="tool-server-scopes"
                            :class="linkClass"
                            @click="limitScopes = !limitScopes"
                        >
                            {{ t("brain.tools.add.limit_scopes") }}
                        </button>
                        <p :class="hintClass">{{ t("brain.tools.add.limit_scopes_hint") }}</p>

                        <div id="tool-server-scopes">
                            <fieldset v-if="limitScopes" class="mt-4" aria-describedby="tool-server-scopes-help">
                                <legend :class="labelClass">{{ t("brain.tools.add.scopes_label") }}</legend>
                                <div
                                    class="mt-2 max-h-56 space-y-1 overflow-y-auto rounded-xl border border-slate-200 p-3 dark:border-slate-700/60"
                                >
                                    <label v-for="scope in loginPage.scopes" :key="scope" class="flex min-h-8 items-start gap-2.5 py-1">
                                        <input
                                            v-model="form.scopes"
                                            type="checkbox"
                                            :value="scope"
                                            :aria-invalid="!!errors.scopes"
                                            class="mt-0.5 h-4 w-4 shrink-0 accent-indigo-600"
                                        />
                                        <span class="min-w-0 break-all font-mono text-xs leading-5 text-slate-800 dark:text-slate-200">{{ scope }}</span>
                                    </label>
                                </div>
                                <p id="tool-server-scopes-help" :class="errors.scopes ? errorClass : hintClass">
                                    {{ errors.scopes || t("brain.tools.add.scopes_hint") }}
                                </p>
                            </fieldset>
                        </div>
                    </div>

                    <div>
                        <button
                            type="button"
                            :aria-expanded="ownClient"
                            aria-controls="tool-server-client"
                            :class="linkClass"
                            @click="ownClient = !ownClient"
                        >
                            {{ t("brain.tools.add.own_client") }}
                        </button>
                        <p :class="hintClass">{{ t("brain.tools.add.own_client_hint") }}</p>

                        <!-- The fields are in the page only while the section is open: a hidden text field
                             next to a password field is what a password manager fills with a saved login -->
                        <div id="tool-server-client">
                            <div v-if="ownClient" class="mt-4 space-y-4">
                                <CopyField
                                    :label="t('brain.tools.add.callback_label')"
                                    :value="callbackUrl"
                                    :hint="t('brain.tools.add.callback_hint')"
                                />
                                <div>
                                    <label for="tool-server-client-id" :class="labelClass">{{ t("brain.tools.add.client_id") }}</label>
                                    <input
                                        id="tool-server-client-id"
                                        v-model="form.clientId"
                                        type="text"
                                        autocomplete="off"
                                        autocapitalize="off"
                                        spellcheck="false"
                                        data-1p-ignore
                                        data-lpignore="true"
                                        data-bwignore="true"
                                        data-form-type="other"
                                        :aria-invalid="!!errors.client_id"
                                        :aria-describedby="errors.client_id ? 'tool-server-client-id-error' : undefined"
                                        class="mt-1 font-mono"
                                        :class="[fieldClass, { '!border-rose-500': errors.client_id }]"
                                    />
                                    <p v-if="errors.client_id" id="tool-server-client-id-error" :class="errorClass">
                                        {{ errors.client_id }}
                                    </p>
                                </div>
                                <SecretField
                                    id="tool-server-client-secret"
                                    v-model="form.clientSecret"
                                    :label="t('brain.tools.add.client_secret')"
                                    :hint="t('brain.tools.add.client_secret_hint')"
                                    :error="errors.client_secret"
                                />
                            </div>
                        </div>
                    </div>
                </template>

                <SecretField
                    v-else-if="auth === 'token'"
                    id="tool-server-token"
                    v-model="form.token"
                    :label="t('brain.tools.add.token_label')"
                    :hint="t('brain.tools.add.token_hint')"
                    :error="errors.token"
                />

                <p v-else class="text-sm text-slate-600 dark:text-slate-400">{{ t("brain.tools.add.no_login") }}</p>
            </template>
        </div>
    </FormDialog>
</template>
