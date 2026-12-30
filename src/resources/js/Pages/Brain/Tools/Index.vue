<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from "vue";
import { Head, Link, router } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout.vue";
import OperatorBar from "@/Components/Brain/Operator/OperatorBar.vue";
import AddConnectionDialog from "@/Components/Brain/Tools/AddConnectionDialog.vue";
import ServiceConnect from "@/Components/Brain/Tools/ServiceConnect.vue";
import ToolReview from "@/Components/Brain/Tools/ToolReview.vue";
import { ASKS_FOR, ask, openLoginPage } from "@/Components/Brain/Tools/requests";
import ConfirmModal from "@/Components/ConfirmModal.vue";
import GoldNotice from "@/Components/License/GoldNotice.vue";
import SecondaryButton from "@/Components/SecondaryButton.vue";
import CreateLink from "@/Components/Ui/CreateLink.vue";
import EmptyState from "@/Components/Ui/EmptyState.vue";
import FormDialog from "@/Components/Ui/FormDialog.vue";
import Notice from "@/Components/Ui/Notice.vue";
import PageHeader from "@/Components/Ui/PageHeader.vue";
import Panel from "@/Components/Ui/Panel.vue";
import StatusPill from "@/Components/Ui/StatusPill.vue";
import Toast from "@/Components/Ui/Toast.vue";
import { useToast } from "@/Composables/useToast";

/**
 * Brain → Tools. The outside tool servers the account owner has connected, their state, and
 * the review of what each of their tools may do. Services the panel knows are connected with
 * one button; any other server by its address.
 *
 * The props are the only copy of the state: every action ends with asking the server for them
 * again, also a failed one, because a refused call may have changed a connection's status.
 *
 * Names, hosts, permissions and errors come from the servers: they are only printed as text.
 */
const props = defineProps({
    connections: { type: Array, required: true },
    // [{ key, name, connection: { id, status } | null }]: the services connected with one button
    services: { type: Array, required: true },
    // { max_enabled_tools, enabled_now }, for the whole account
    limits: { type: Object, required: true },
    callback_url: { type: String, required: true },
    licensed: { type: Boolean, required: true },
});

const { t, te, locale } = useI18n();
const { toast, showToast, dismiss } = useToast({ flash: true });

const linkClass =
    "text-sm font-medium text-indigo-600 hover:text-indigo-500 dark:text-indigo-400 dark:hover:text-indigo-300";

const statuses = computed(() => ({
    connected: { tone: "success", label: t("brain.tools.status.connected") },
    needs_reauth: {
        tone: "warning",
        label: t("brain.tools.status.needs_reauth"),
        text: t("brain.tools.list.needs_reauth_text"),
    },
    error: { tone: "danger", label: t("brain.tools.status.error"), text: t("brain.tools.list.error_text") },
    pending: { tone: "neutral", label: t("brain.tools.status.pending") },
}));

const DAY = 86400;

const ago = (iso) => {
    const date = new Date(iso);
    const seconds = Math.max(0, (Date.now() - date) / 1000);

    if (seconds >= 7 * DAY) return new Intl.DateTimeFormat(locale.value, { dateStyle: "medium" }).format(date);

    const [unit, size] = seconds < 3600 ? ["minute", 60] : seconds < DAY ? ["hour", 3600] : ["day", DAY];

    return new Intl.RelativeTimeFormat(locale.value, { style: "short", numeric: "auto" }).format(
        -Math.floor(seconds / size),
        unit,
    );
};

// --- Keeping up with the server -------------------------------------------------------
let mounted = true;
const bar = ref(null);

const sync = () =>
    new Promise((resolve) => {
        // The user has moved on to another page, which has its own props
        if (!mounted) return resolve();

        router.reload({
            // With `flash`, or the message of the last redirect would be shown again
            only: ["connections", "services", "limits", "licensed", "license", "flash"],
            // The action before it has already said that there is no connection
            onNetworkError: () => false,
            onFinish: () => {
                // Whether Brain has a tool to use depends on the connections
                bar.value?.load();
                resolve();
            },
        });
    });

// { name, text }: something to know about a connection that does not go away by itself, unlike a toast
const warning = ref(null);
// Connection id => the action in progress; one at a time for each connection
const busy = reactive({});
const expanded = reactive({});

const togglePause = async (connection) => {
    if (busy[connection.id]) return;

    busy[connection.id] = "pause";
    const paused = !connection.paused;
    const { failure } = await ask(
        window.axios.put(`/brain/tools/connections/${connection.id}/pause`, { paused }),
        t,
    );
    await sync();
    delete busy[connection.id];

    if (failure) tellFailure(connection, failure.message);
    else if (paused) showToast(t("brain.tools.notes.paused", { name: connection.name }));
    else showToast(t("brain.tools.notes.resumed", { name: connection.name }));
};

const refresh = async (connection) => {
    if (busy[connection.id]) return;

    busy[connection.id] = "refresh";
    warning.value = null;

    const { answer, failure } = await ask(
        window.axios.post(`/brain/tools/connections/${connection.id}/refresh`),
        t,
    );
    await sync();
    delete busy[connection.id];

    if (failure) showToast(failure.message, false);
    else showToast(summary(answer.report));

    reloadReview(connection.id);
};

/** The tools of a connection may differ now; choices not saved yet stay where the tool is the same. */
const reloadReview = (id) => {
    if (reviewing.value === id) review.value?.load();
};

const summary = (report) => {
    const parts = [
        report.added.length && t("brain.tools.report.added", { count: report.added.length }),
        report.changed.length && t("brain.tools.report.changed", { count: report.changed.length }),
        report.missing.length && t("brain.tools.report.missing", { count: report.missing.length }),
        report.switched_off.length && t("brain.tools.report.switched_off", { count: report.switched_off.length }),
        report.skipped && t("brain.tools.report.skipped", { count: report.skipped }),
    ].filter(Boolean);

    return parts.length ? parts.join(" · ") : t("brain.tools.report.nothing_new");
};

// --- Signing in -----------------------------------------------------------------------
const login = reactive({ show: false, connection: null, refusal: null });

const openLogin = (connection = null, refusal = null) => {
    dismiss();
    warning.value = null;
    Object.assign(login, { show: true, connection, refusal });
};

// --- Services connected with one button -----------------------------------------------
// How the tile of a service looks; one without an entry here gets the plain look
const SERVICE_LOOKS = {
    "aderlo-cloud": { icon: "☁️", page: "marketplace.aderlo-cloud" },
    telofia: { icon: "📞", page: "marketplace.telofia" },
    voxiora: { icon: "🎙️", page: "marketplace.voxiora" },
    gapli: { icon: "🛒", page: "marketplace.gapli" },
    "aiagenthub-social": { icon: "📣", page: "marketplace.aiagenthub-social" },
    higgsfield: { icon: "🎬", page: "marketplace.higgsfield" },
    stripe: { icon: "💳" },
};

const tiles = computed(() =>
    props.services.map((service) => {
        const text = `brain.tools.services.texts.${service.key}`;

        return { service, icon: "🔌", page: null, ...SERVICE_LOOKS[service.key], text: te(text) ? t(text) : "" };
    }),
);

const hasTools = (connection) => connection.counts.total > 0 && connection.status !== "pending";

/** The tools of a service's connection, once the list has it: it may have been made in another tab. */
const reviewService = async (id) => {
    await sync();

    const connection = props.connections.find((one) => one.id === id);

    if (connection && hasTools(connection)) openReview(connection);
    else list.value?.focus();
};

// The return from a service's sign-in page names the connection whose tools to show: `?review=<id>`
const reviewFromLink = () => {
    const id = new URLSearchParams(window.location.search).get("review");
    const connection = props.connections.find((one) => String(one.id) === id);

    if (connection && props.licensed && hasTools(connection)) openReview(connection);
};

/** Whether a dialog is open: one opened while a request was running is not replaced or left by its answer. */
const inDialog = () =>
    login.show || disconnecting.value.show || afterDropping.value !== null || !!review.value?.trying || !!bar.value?.inDialog;

// By now the owner may be busy with another connection, so these name the one they are about
const tellConnected = ({ id, name }, note) => {
    warning.value = note ? { name, text: note } : null;
    if (!note) showToast(t("brain.tools.notes.connected", { name }));
    reloadReview(id);
};

const tellFailure = ({ name }, message) => {
    if (message) showToast(`${name}: ${message}`, false);
};

const onConnected = async ({ connection, warning: note }) => {
    login.show = false;
    await sync();
    tellConnected(connection, note);
};

const signInAgain = async (connection) => {
    // A pasted token is never sent back to the page, so a new one has to be asked for
    if (connection.auth === "token") return openLogin(connection);
    if (busy[connection.id]) return;

    busy[connection.id] = "login";
    warning.value = null;

    const { answer, failure } = await ask(
        window.axios.post(`/brain/tools/connections/${connection.id}/reconnect`),
        t,
    );

    // Stays busy while the browser is leaving
    const interrupted = inDialog();
    if (answer?.authorize_url && !interrupted && openLoginPage(answer.authorize_url)) return;

    await sync();
    delete busy[connection.id];

    if (answer?.authorize_url) {
        return interrupted
            ? showToast(t("brain.tools.notes.login_again", { name: connection.name, action: loginAction(connection) }), false)
            : tellFailure(connection, t("brain.tools.failures.login_address"));
    }
    if (answer) return tellConnected(connection, answer.warning);

    const current = props.connections.find(({ id }) => id === connection.id);
    const stillWaits = ["pending", "needs_reauth"].includes(current?.status);

    if (ASKS_FOR[failure.reason] && stillWaits && !inDialog()) openLogin(current, failure);
    else tellFailure(connection, failure.message);
};

const loginAction = ({ status }) =>
    status === "pending" ? t("brain.tools.actions.finish_login") : t("brain.tools.actions.connect_again");

// --- Disconnecting --------------------------------------------------------------------
// A new object each time the dialog is opened, so that a late answer changes only the one it belongs to
const disconnecting = ref({ show: false, connection: null, processing: false, failure: "" });
const list = ref(null);

const askToDisconnect = (connection) => {
    disconnecting.value = { show: true, connection, processing: false, failure: "" };
};

const disconnect = async () => {
    const dialog = disconnecting.value;
    if (dialog.processing) return;

    const { id, name, status } = dialog.connection;
    dialog.processing = true;
    dialog.failure = "";
    warning.value = null;

    const { failure } = await ask(window.axios.delete(`/brain/tools/connections/${id}`), t);
    await sync();
    dialog.processing = false;

    const gone = !props.connections.some((connection) => connection.id === id);

    if (failure && !gone) {
        if (dialog.show) dialog.failure = failure.message;
        else tellFailure(dialog.connection, failure.message);
        return;
    }

    showToast(status === "pending" ? t("brain.tools.notes.removed", { name }) : t("brain.tools.notes.disconnected", { name }));
    if (!dialog.show) return;

    dialog.show = false;
    // A closing dialog gives focus back to the button that opened it, which has gone with its row
    setTimeout(() => list.value?.focus({ preventScroll: true }), 250);
};

// --- Reviewing the tools --------------------------------------------------------------
const reviewing = ref(null);
const review = ref(null);
const reviewArea = ref(null);
const reviewed = computed(() => props.connections.find(({ id }) => id === reviewing.value) ?? null);

// What to do once the owner agrees to drop the unsaved choices, or null when nothing is asked
const afterDropping = ref(null);

/** Goes on at once, or after asking when that would lose unsaved choices. */
const leaveReview = (next) => {
    if (review.value?.unsaved) afterDropping.value = next;
    else next();
};

const dropChoices = async () => {
    const next = afterDropping.value;
    afterDropping.value = null;
    reviewing.value = null;
    await nextTick();
    next();
};

const openReview = (connection) => {
    if (reviewing.value === connection.id) return reviewArea.value?.focus();

    leaveReview(async () => {
        reviewing.value = connection.id;
        await nextTick();
        reviewArea.value?.focus({ preventScroll: true });
        reviewArea.value?.scrollIntoView({ block: "start" });
    });
};

const closeReview = () => {
    const button = `brain-tools-review-${reviewing.value}`;

    leaveReview(async () => {
        reviewing.value = null;
        await nextTick();
        document.getElementById(button)?.focus();
    });
};

// --- Leaving the page -----------------------------------------------------------------
const stopWatchingVisits = router.on("before", (event) => {
    const { visit } = event.detail;

    // Partial reloads keep the page and what was chosen on it
    if (visit.prefetch || visit.only.length > 0 || !review.value?.unsaved) return;

    event.preventDefault();
    afterDropping.value = () => router.visit(visit.url, visit);
});

const warnBeforeUnload = (event) => {
    if (review.value?.unsaved) event.preventDefault();
};

const closeDialogs = () => {
    login.show = false;
    disconnecting.value.show = false;
};

// The browser's Back button from a login page may bring this page back exactly as it was left
const wakeUp = (event) => {
    if (!event.persisted) return;

    closeDialogs();
    Object.keys(busy).forEach((id) => delete busy[id]);
    sync();
};

onMounted(() => {
    window.addEventListener("beforeunload", warnBeforeUnload);
    window.addEventListener("pageshow", wakeUp);
    reviewFromLink();
});

onBeforeUnmount(() => {
    mounted = false;
    stopWatchingVisits();
    window.removeEventListener("beforeunload", warnBeforeUnload);
    window.removeEventListener("pageshow", wakeUp);
});

// The licence may end while the page is open: only disconnecting still works then
watch(
    () => props.licensed,
    (licensed) => {
        if (licensed) return;

        login.show = false;
        reviewing.value = null;
        afterDropping.value = null;
    },
);
</script>

<template>
    <Head :title="t('brain.tools.title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :title="t('brain.tools.title')" :subtitle="t('brain.tools.subtitle')">
                <CreateLink v-if="licensed" @click="leaveReview(() => openLogin())">
                    {{ t("brain.tools.add.button") }}
                </CreateLink>
            </PageHeader>
        </template>

        <div class="mx-auto flex max-w-5xl flex-col gap-4">
            <GoldNotice
                v-if="!licensed"
                feature="brain_external_tools"
                :message="t('license.gating.brain_external_tools_locked')"
            />

            <OperatorBar v-if="licensed || connections.length" ref="bar" :licensed="licensed" @notify="showToast" />

            <Notice v-if="warning" tone="warning" :title="warning.name">{{ warning.text }}</Notice>

            <Panel v-if="licensed && tiles.length" :title="t('brain.tools.services.title')" flush>
                <p class="px-5 text-sm text-slate-600 dark:text-slate-400">{{ t("brain.tools.services.text") }}</p>
                <ul
                    class="mt-4 divide-y divide-slate-200 border-t border-slate-200 dark:divide-slate-700/60 dark:border-slate-700/60"
                >
                    <li
                        v-for="tile in tiles"
                        :key="tile.service.key"
                        class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 px-5 py-4"
                    >
                        <div class="flex min-w-0 flex-1 basis-72 items-start gap-3">
                            <span
                                class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-slate-100 text-lg dark:bg-slate-700/60"
                                aria-hidden="true"
                            >
                                {{ tile.icon }}
                            </span>
                            <div class="min-w-0 text-sm text-slate-600 dark:text-slate-400">
                                <p class="wrap-anywhere font-semibold text-slate-900 dark:text-white">{{ tile.service.name }}</p>
                                <p v-if="tile.text" class="mt-0.5">{{ tile.text }}</p>
                                <Link v-if="tile.page" :href="route(tile.page)" class="mt-1 inline-block" :class="linkClass">
                                    {{ t("brain.tools.services.about") }}
                                </Link>
                            </div>
                        </div>
                        <ServiceConnect
                            class="sm:ml-auto"
                            :service="tile.service"
                            on-tools-page
                            :through="leaveReview"
                            @review="reviewService"
                        />
                    </li>
                </ul>
            </Panel>

            <div ref="list" tabindex="-1" class="focus:outline-none">
                <Panel :title="t('brain.tools.list.title')" flush>
                    <template v-if="connections.length" #actions>
                        <span class="tabular-nums text-slate-600 dark:text-slate-400">
                            {{ t("brain.tools.enabled_account", { count: limits.enabled_now, max: limits.max_enabled_tools }) }}
                        </span>
                    </template>

                    <EmptyState
                        v-if="connections.length === 0"
                        :title="t('brain.tools.list.empty_title')"
                        :description="t('brain.tools.list.empty_text')"
                    >
                        <CreateLink v-if="licensed" @click="openLogin()">{{ t("brain.tools.add.button") }}</CreateLink>
                    </EmptyState>

                    <ul
                        v-else
                        class="divide-y divide-slate-200 border-t border-slate-200 dark:divide-slate-700/60 dark:border-slate-700/60"
                    >
                        <li v-for="connection in connections" :key="connection.id" class="space-y-3 px-5 py-4">
                            <div class="flex flex-wrap items-start justify-between gap-x-6 gap-y-3">
                                <div class="min-w-0 flex-1 basis-72 text-sm text-slate-600 dark:text-slate-400">
                                    <p class="flex flex-wrap items-center gap-2">
                                        <span class="min-w-0 wrap-anywhere font-semibold text-slate-900 dark:text-white">{{ connection.name }}</span>
                                        <StatusPill :tone="statuses[connection.status].tone">
                                            {{ statuses[connection.status].label }}
                                        </StatusPill>
                                        <StatusPill v-if="connection.paused" tone="warning">{{ t("brain.tools.list.paused") }}</StatusPill>
                                        <StatusPill v-if="connection.counts.changed" tone="warning">
                                            {{ t("brain.tools.list.changed", { count: connection.counts.changed }) }}
                                        </StatusPill>
                                    </p>
                                    <p v-if="connection.host !== connection.name" class="mt-1 break-all">{{ connection.host }}</p>

                                    <p v-if="connection.status === 'pending'" class="mt-1">{{ t("brain.tools.list.pending") }}</p>
                                    <template v-else>
                                        <p class="mt-1 tabular-nums">
                                            <template v-if="connection.tools_synced_at">
                                                {{ t("brain.tools.list.enabled", { count: connection.counts.enabled, total: connection.counts.total }) }}
                                            </template>
                                            <template v-else>{{ t("brain.tools.list.unread") }}</template>
                                        </p>
                                        <p class="mt-1">
                                            {{
                                                connection.last_used_at
                                                    ? t("brain.tools.list.last_used", { when: ago(connection.last_used_at) })
                                                    : t("brain.tools.list.never_used")
                                            }}
                                        </p>
                                    </template>

                                    <p v-if="statuses[connection.status].text" class="mt-1 text-slate-900 dark:text-white">
                                        {{ statuses[connection.status].text }}
                                    </p>
                                    <p v-if="connection.paused" class="mt-1 text-slate-900 dark:text-white">
                                        {{ t("brain.tools.list.paused_text") }}
                                    </p>
                                    <!-- As it was recorded, in English: for whoever looks after the server -->
                                    <p
                                        v-if="connection.last_error && connection.status !== 'connected'"
                                        class="mt-1 wrap-anywhere text-xs"
                                    >
                                        {{ t("brain.tools.list.details") }} {{ connection.last_error }}
                                    </p>
                                </div>

                                <div class="flex flex-wrap gap-2">
                                    <template v-if="licensed">
                                        <SecondaryButton
                                            v-if="connection.status === 'pending' || connection.status === 'needs_reauth'"
                                            :disabled="!!busy[connection.id]"
                                            @click="leaveReview(() => signInAgain(connection))"
                                        >
                                            <template v-if="busy[connection.id] === 'login'">{{ t("brain.tools.actions.connecting") }}</template>
                                            <template v-else>{{ loginAction(connection) }}</template>
                                        </SecondaryButton>
                                        <SecondaryButton
                                            v-if="hasTools(connection)"
                                            :id="`brain-tools-review-${connection.id}`"
                                            @click="openReview(connection)"
                                        >
                                            {{ t("brain.tools.actions.tools") }}
                                        </SecondaryButton>
                                        <SecondaryButton
                                            v-if="connection.status === 'connected' || connection.status === 'error'"
                                            :disabled="!!busy[connection.id]"
                                            @click="refresh(connection)"
                                        >
                                            {{ busy[connection.id] === "refresh" ? t("brain.tools.actions.refreshing") : t("common.refresh") }}
                                        </SecondaryButton>
                                    </template>
                                    <SecondaryButton
                                        v-if="connection.status !== 'pending'"
                                        :disabled="!!busy[connection.id]"
                                        @click="togglePause(connection)"
                                    >
                                        {{ connection.paused ? t("brain.tools.actions.resume") : t("brain.tools.actions.pause") }}
                                    </SecondaryButton>
                                    <SecondaryButton :disabled="!!busy[connection.id]" @click="askToDisconnect(connection)">
                                        {{ connection.status === "pending" ? t("brain.tools.actions.remove") : t("brain.tools.actions.disconnect") }}
                                    </SecondaryButton>
                                </div>
                            </div>

                            <div v-if="connection.scopes.length && connection.status !== 'pending'">
                                <button
                                    type="button"
                                    :aria-expanded="!!expanded[connection.id]"
                                    :class="linkClass"
                                    @click="expanded[connection.id] = !expanded[connection.id]"
                                >
                                    {{ t("brain.tools.list.permissions", { count: connection.scopes.length }) }}
                                </button>
                                <ul v-if="expanded[connection.id]" class="mt-2 flex flex-wrap gap-1.5">
                                    <li
                                        v-for="scope in connection.scopes"
                                        :key="scope"
                                        class="min-w-0 break-all rounded-lg bg-slate-100 px-2 py-1 font-mono text-xs text-slate-900 dark:bg-slate-700/60 dark:text-slate-100"
                                    >
                                        {{ scope }}
                                    </li>
                                </ul>
                            </div>
                        </li>
                    </ul>
                </Panel>
            </div>

            <div v-if="licensed && reviewed" ref="reviewArea" tabindex="-1" class="scroll-mt-24 focus:outline-none">
                <ToolReview
                    :key="reviewed.id"
                    ref="review"
                    :connection="reviewed"
                    :limits="limits"
                    @close="closeReview"
                    @changed="sync"
                />
            </div>
        </div>

        <AddConnectionDialog
            :show="login.show"
            :connection="login.connection"
            :refusal="login.refusal"
            :callback-url="callback_url"
            @close="login.show = false"
            @connected="onConnected"
            @changed="sync"
        />

        <FormDialog
            :show="disconnecting.show"
            max-width="md"
            :title="disconnecting.connection?.status === 'pending' ? t('brain.tools.disconnect.remove_title') : t('brain.tools.disconnect.title')"
            :processing="disconnecting.processing"
            :submit-label="disconnecting.connection?.status === 'pending' ? t('brain.tools.actions.remove') : t('brain.tools.actions.disconnect')"
            :processing-label="t('common.processing')"
            :toast="disconnecting.failure ? { message: disconnecting.failure, success: false } : null"
            @close="disconnecting.show = false"
            @submit="disconnect"
        >
            <p class="wrap-anywhere text-sm font-medium text-slate-900 dark:text-white">{{ disconnecting.connection?.name }}</p>
            <p class="mt-2 text-sm text-slate-600 dark:text-slate-400">
                {{
                    disconnecting.connection?.status === "pending"
                        ? t("brain.tools.disconnect.remove_text")
                        : t("brain.tools.disconnect.text")
                }}
            </p>
        </FormDialog>

        <ConfirmModal
            :show="afterDropping !== null"
            :title="t('brain.tools.leave.title')"
            :message="t('brain.tools.leave.text')"
            :confirm-text="t('brain.tools.leave.drop')"
            :cancel-text="t('brain.tools.leave.stay')"
            @close="afterDropping = null"
            @confirm="dropChoices"
        />

        <Toast :toast="toast" @close="dismiss" />
    </AuthenticatedLayout>
</template>
