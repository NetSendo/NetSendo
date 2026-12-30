<script setup>
import { onBeforeUnmount, ref, watch } from "vue";
import { useI18n } from "vue-i18n";
import Modal from "@/Components/Modal.vue";
import PrimaryButton from "@/Components/PrimaryButton.vue";
import SecondaryButton from "@/Components/SecondaryButton.vue";
import CopyField from "@/Components/Ui/CopyField.vue";
import Notice from "@/Components/Ui/Notice.vue";
import { planFailure } from "./planFailure";

/**
 * Connects a ChatGPT plan: shows a one-time code to type on OpenAI's page and asks the server
 * whether that has happened, until it has, the code runs out or the dialog is closed.
 */
const props = defineProps({
    open: { type: Boolean, required: true },
    // OpenAI's page the code is typed on
    page: { type: String, default: "" },
    // No plan was connected before: this sign-in moves Brain's model settings to the plan
    first: { type: Boolean, default: false },
});

// changed: the plan has to be read again. Either the server said how the sign-in ended, or the
// dialog closed after showing a code: the sign-in may have succeeded in that very moment
const emit = defineEmits(["close", "changed"]);

const { t } = useI18n();

const LOGIN = "/settings/chatgpt-plan/login";
const MIN_INTERVAL = 3;

// starting, waiting, connected, expired, failed, or refused (with the reason in `refusal`)
const state = ref("starting");
const code = ref("");
const refusal = ref("");
const secondsLeft = ref(0);
// Whether a code has been shown since the dialog opened
let issued = false;
// The last question whether the code was typed got no answer; the next one may
const unanswered = ref(false);

// Goes up with every new code and when the dialog closes. An answer is used only while the
// number it was asked under is still the current one.
let attempt = 0;
let deadline = 0;
let interval = MIN_INTERVAL;
let pollTimer = null;
let clock = null;
// { controller, request } of the question on its way
let polling = null;

// Getting a code and giving it up reach the server one after another: in another order it
// could forget the newest code, or keep an older one than the dialog shows
let queue = Promise.resolve();
const inTurn = (request) => (queue = queue.catch(() => {}).then(request));

const stopTimers = () => {
    clearTimeout(pollTimer);
    clearInterval(clock);
};

const endAttempt = () => {
    attempt++;
    stopTimers();
    polling?.controller.abort();
    polling = null;
};

const finish = (result) => {
    stopTimers();
    state.value = result;
};

const start = async () => {
    endAttempt();
    const mine = attempt;
    state.value = "starting";
    refusal.value = "";
    unanswered.value = false;

    let response;
    try {
        response = await inTurn(() => (mine === attempt ? window.axios.post(LOGIN) : null));
    } catch (error) {
        if (mine !== attempt) return;
        refusal.value = planFailure(error.response, t);
        return finish("refused");
    }
    if (mine !== attempt) return;

    const { user_code, interval: seconds, expires_at } = response.data;
    // By the server's clock: the one of this computer may be wrong by more than the code lasts
    const now = Date.parse(response.headers?.date) || Date.now();

    issued = true;
    code.value = user_code;
    interval = Math.max(MIN_INTERVAL, Number(seconds) || 0);
    deadline = Date.now() + Date.parse(expires_at) - now;
    state.value = "waiting";
    clock = setInterval(tick, 1000);
    tick();
    pollLater();
};

const tick = () => {
    secondsLeft.value = Math.max(0, Math.floor((deadline - Date.now()) / 1000));
    if (secondsLeft.value === 0) finish("expired");
};

const pollLater = () => {
    if (state.value === "waiting") pollTimer = setTimeout(poll, interval * 1000);
};

const poll = async () => {
    const mine = attempt;
    const controller = new AbortController();
    const request = window.axios.get(LOGIN, { signal: controller.signal });
    polling = { controller, request };

    let status;
    try {
        status = (await request).data.status;
        if (mine === attempt) polling = null;
    } catch (error) {
        if (mine !== attempt) return;
        polling = null;

        // Asking again would not help
        if ([401, 403, 404].includes(error.response?.status)) {
            refusal.value = planFailure(error.response, t);
            return finish("refused");
        }

        unanswered.value = true;
        return pollLater();
    }
    if (mine !== attempt) return;

    unanswered.value = false;

    if (status === "pending") return pollLater();

    // Also when the time ran out while the answer was on its way
    finish(["connected", "expired"].includes(status) ? status : "failed");
    emit("changed");
};

/** Forgets the code, here and on the server, unless it has already served its purpose. */
const leave = () => {
    const asked = polling?.request;
    const shown = issued;
    const pending = ["starting", "waiting"].includes(state.value) || !!asked;

    // The question on its way is not aborted: the server may be connecting the plan because of
    // it. Its answer is not used, only its end is waited for.
    polling = null;
    endAttempt();
    issued = false;

    const given = pending ? inTurn(() => window.axios.delete(LOGIN)) : null;
    Promise.allSettled([given, asked]).then(() => shown && emit("changed"));
};

watch(
    () => props.open,
    (open) => (open ? start() : leave()),
);

onBeforeUnmount(() => {
    if (props.open) leave();
});

const asClock = (seconds) => `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, "0")}`;
</script>

<template>
    <Modal :show="open" max-width="lg" @close="$emit('close')">
        <div class="flex max-h-[calc(100vh-3rem)] flex-col">
            <header
                class="flex items-center justify-between gap-4 border-b border-slate-200 px-6 py-4 dark:border-slate-700/60"
            >
                <h2 class="text-lg font-semibold text-slate-900 dark:text-white">{{ t("ai.plan.login.title") }}</h2>
                <button
                    type="button"
                    :aria-label="t('common.close')"
                    class="-mr-2 flex h-9 w-9 shrink-0 items-center justify-center rounded-lg text-slate-600 transition-colors hover:bg-slate-100 hover:text-slate-900 dark:text-slate-400 dark:hover:bg-slate-700/60 dark:hover:text-white"
                    @click="$emit('close')"
                >
                    <svg
                        aria-hidden="true"
                        class="h-5 w-5"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        viewBox="0 0 24 24"
                    >
                        <path stroke-linecap="round" d="M6 6l12 12M18 6L6 18" />
                    </svg>
                </button>
            </header>

            <div class="min-h-0 flex-1 overflow-y-auto px-6 py-5 text-sm text-slate-600 dark:text-slate-400">
                <p v-if="state === 'starting'" role="status">{{ t("ai.plan.login.starting") }}</p>

                <div v-else-if="state === 'waiting'" class="space-y-5">
                    <ol class="space-y-4">
                        <li>
                            <p class="font-medium text-slate-900 dark:text-white">1. {{ t("ai.plan.login.step_page") }}</p>
                            <a
                                :href="page"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="mt-2 inline-flex min-h-10 items-center rounded-xl bg-indigo-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-indigo-500 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-500"
                            >
                                {{ t("ai.plan.login.open_page") }}
                            </a>
                        </li>
                        <li>
                            <p class="font-medium text-slate-900 dark:text-white">2. {{ t("ai.plan.login.step_code") }}</p>
                            <CopyField
                                :value="code"
                                class="mt-2 [&_code]:text-lg [&_code]:font-semibold [&_code]:tracking-widest"
                            />
                        </li>
                    </ol>

                    <div>
                        <p role="status" class="font-medium text-slate-900 dark:text-white">
                            {{ unanswered ? t("ai.plan.login.unanswered") : t("ai.plan.login.waiting") }}
                        </p>
                        <p class="mt-1 tabular-nums">{{ t("ai.plan.login.valid_for", { time: asClock(secondsLeft) }) }}</p>
                    </div>

                    <div class="space-y-3 border-t border-slate-200 pt-4 dark:border-slate-700/60">
                        <p>{{ t("ai.plan.login.refused_hint") }}</p>
                        <p>{{ t("ai.plan.login.privacy") }}</p>
                        <p>{{ t("ai.plan.login.limits") }}</p>
                    </div>
                </div>

                <Notice v-else-if="state === 'connected'" tone="success" :title="t('ai.plan.login.connected_title')">
                    {{ t("ai.plan.login.connected_text") }}
                    <p v-if="first" class="mt-2">{{ t("ai.plan.login.connected_moved") }}</p>
                </Notice>
                <Notice v-else-if="state === 'expired'" tone="warning" :title="t('ai.plan.login.expired_title')">
                    {{ t("ai.plan.login.expired_text") }}
                </Notice>
                <Notice v-else tone="danger" :title="t('ai.plan.login.failed_title')">
                    {{ state === "refused" ? refusal : t("ai.plan.login.failed_text") }}
                </Notice>
            </div>

            <footer
                class="flex flex-wrap items-center justify-end gap-3 border-t border-slate-200 px-6 py-4 dark:border-slate-700/60"
            >
                <PrimaryButton v-if="state === 'connected'" type="button" @click="$emit('close')">
                    {{ t("ai.plan.login.done") }}
                </PrimaryButton>
                <template v-else>
                    <SecondaryButton @click="$emit('close')">{{ t("common.cancel") }}</SecondaryButton>
                    <PrimaryButton v-if="!['starting', 'waiting'].includes(state)" type="button" @click="start">
                        {{ t("ai.plan.login.new_code") }}
                    </PrimaryButton>
                </template>
            </footer>
        </div>
    </Modal>
</template>
