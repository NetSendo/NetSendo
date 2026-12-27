<script setup>
import { ref, watch } from "vue";
import { useI18n } from "vue-i18n";
import EmptyState from "@/Components/Ui/EmptyState.vue";
import Panel from "@/Components/Ui/Panel.vue";
import StatusPill from "@/Components/Ui/StatusPill.vue";
import SecondaryButton from "@/Components/SecondaryButton.vue";
import { formatWhen, threadTitle } from "@/Components/Crm/directMail";

/**
 * One-to-one correspondence with a person: conversations, the newest one open, with the
 * mails sent from here and the person's replies in the order they happened.
 */
const props = defineProps({
    // As DirectMailService::threadsFor() gives them: newest conversation first
    threads: { type: Array, default: () => [] },
    contactName: { type: String, default: "" },
    // False when there is nobody to write to. A blocked address still opens the form,
    // which says why.
    canSend: { type: Boolean, default: false },
});

defineEmits(["compose", "reply"]);

const { t, te } = useI18n();

const openIds = ref(new Set());

// Also after a reload: the conversation just written in moves to the top
watch(
    () => props.threads[0]?.id,
    (id) => {
        if (id) openIds.value.add(id);
    },
    { immediate: true },
);

const toggle = (id) => {
    if (!openIds.value.delete(id)) openIds.value.add(id);
};

// Replies shown with what they quote
const wholeIds = ref(new Set());

const toggleWhole = (id) => {
    if (!wholeIds.value.delete(id)) wholeIds.value.add(id);
};

const isWhole = (message) => message.has_full_body && wholeIds.value.has(message.id);

// Many mailboxes are named after their address: say it once
const mailboxLabel = ({ name, from_email }) =>
    name && name !== from_email ? `${name} <${from_email}>` : from_email;

const isOutbound = (message) => message.direction === "outbound";
const isRefused = (message) => ["failed", "blocked"].includes(message.status);

const refusalText = ({ status, error }) => {
    if (status === "failed") return t("crm.direct_mail.status.failed", { reason: error || "—" });

    const key = `crm.direct_mail.reason.${error}`;
    return t("crm.direct_mail.status.blocked", { reason: te(key) ? t(key) : error || "—" });
};
</script>

<template>
    <Panel :title="$t('crm.direct_mail.title')" flush>
        <template v-if="canSend && threads.length" #actions>
            <SecondaryButton @click="$emit('compose')">
                {{ $t("crm.direct_mail.new_message") }}
            </SecondaryButton>
        </template>

        <EmptyState v-if="!threads.length" :title="$t('crm.direct_mail.empty')">
            <SecondaryButton v-if="canSend" @click="$emit('compose')">
                {{ $t("crm.direct_mail.new_message") }}
            </SecondaryButton>
        </EmptyState>

        <ul
            v-else
            class="divide-y divide-slate-200 border-t border-slate-200 dark:divide-slate-700/60 dark:border-slate-700/60"
        >
            <li v-for="(thread, index) in threads" :key="thread.id">
                <h3>
                    <button
                        type="button"
                        :aria-expanded="openIds.has(thread.id)"
                        :aria-controls="`direct-thread-${thread.id}`"
                        class="flex w-full items-start gap-3 px-5 py-4 text-left transition-colors hover:bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-indigo-500 dark:hover:bg-slate-700/20"
                        :class="index === threads.length - 1 && !openIds.has(thread.id) ? 'rounded-b-2xl' : ''"
                        @click="toggle(thread.id)"
                    >
                        <svg
                            aria-hidden="true"
                            class="mt-0.5 h-4 w-4 shrink-0 text-slate-500 transition-transform dark:text-slate-400"
                            :class="openIds.has(thread.id) ? 'rotate-90' : ''"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            viewBox="0 0 24 24"
                        >
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                        </svg>
                        <span
                            class="flex min-w-0 flex-1 flex-col gap-x-4 gap-y-1 sm:flex-row sm:items-baseline sm:justify-between"
                        >
                            <span
                                class="min-w-0 text-sm font-semibold text-slate-900 dark:text-white"
                                :class="openIds.has(thread.id) ? 'break-words' : 'truncate'"
                            >
                                {{ threadTitle(thread) }}
                            </span>
                            <span class="shrink-0 text-xs tabular-nums text-slate-600 dark:text-slate-400">
                                {{ $t("crm.direct_mail.messages_count", { count: thread.messages.length }) }}
                                · {{ formatWhen(thread.last_message_at) }}
                            </span>
                        </span>
                    </button>
                </h3>

                <div v-show="openIds.has(thread.id)" :id="`direct-thread-${thread.id}`" class="px-5 pb-5 pt-1">
                    <ol class="space-y-5">
                        <li v-for="message in thread.messages" :key="message.id" class="flex gap-3">
                            <span
                                aria-hidden="true"
                                class="w-4 shrink-0 text-center text-sm text-slate-500 dark:text-slate-400"
                                >{{ isOutbound(message) ? "→" : "←" }}</span
                            >
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                    <p class="min-w-0 break-words text-sm text-slate-600 dark:text-slate-400">
                                        <span class="font-semibold text-slate-900 dark:text-white">{{
                                            isOutbound(message)
                                                ? message.author || $t("crm.direct_mail.you")
                                                : contactName
                                        }}</span>
                                        <template v-if="isOutbound(message) && message.mailbox">
                                            · {{ mailboxLabel(message.mailbox) }}
                                        </template>
                                    </p>
                                    <time
                                        :datetime="message.at"
                                        class="shrink-0 text-xs tabular-nums text-slate-600 dark:text-slate-400"
                                    >
                                        {{ formatWhen(message.at) }}
                                    </time>
                                    <StatusPill
                                        v-if="isOutbound(message) && !isRefused(message)"
                                        :tone="message.status === 'sent' ? 'success' : 'info'"
                                        class="sm:ml-auto"
                                    >
                                        {{ $t(`crm.direct_mail.status.${message.status}`) }}
                                    </StatusPill>
                                </div>
                                <StatusPill
                                    v-if="isOutbound(message) && isRefused(message)"
                                    tone="danger"
                                    wrap
                                    class="mt-2"
                                >
                                    {{ refusalText(message) }}
                                </StatusPill>
                                <p
                                    v-if="message.body === null"
                                    class="mt-2 text-sm italic text-slate-600 dark:text-slate-400"
                                >
                                    {{ $t("crm.direct_mail.body_removed") }}
                                </p>
                                <!-- One line in the source: white-space is kept -->
                                <p
                                    v-else-if="message.body"
                                    class="mt-2 whitespace-pre-line break-words text-sm text-slate-800 dark:text-slate-200"
                                >{{ isWhole(message) ? message.body_full : message.body }}</p>
                                <button
                                    v-if="message.has_full_body"
                                    type="button"
                                    class="mt-1 rounded py-1 text-left text-xs font-medium text-indigo-600 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-500 dark:text-indigo-400"
                                    @click="toggleWhole(message.id)"
                                >
                                    {{ isWhole(message) ? $t("crm.direct_mail.hide_full") : $t("crm.direct_mail.show_full") }}
                                </button>
                            </div>
                        </li>
                    </ol>
                    <div v-if="canSend" class="mt-4 flex justify-end">
                        <SecondaryButton @click="$emit('reply', thread)">
                            {{ $t("crm.direct_mail.reply") }}
                        </SecondaryButton>
                    </div>
                </div>
            </li>
        </ul>
    </Panel>
</template>
