<script setup>
import { computed, ref, watch } from "vue";
import { useI18n } from "vue-i18n";
import axios from "axios";
import { replySubject } from "@/Components/Crm/directMail";
import FormDialog from "@/Components/Ui/FormDialog.vue";
import Notice from "@/Components/Ui/Notice.vue";
import { fieldClass, hintClass, labelClass } from "@/Components/Ui/fieldClass";

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
    contact: {
        type: Object,
        required: true,
    },
    mailboxes: {
        type: Array,
        default: () => [],
    },
    // The conversation to answer in; without it the mail starts a new one
    thread: {
        type: Object,
        default: null,
    },
    // Whether this person may be written to: { blocked, reason, warnings }
    emailCheck: {
        type: Object,
        default: null,
    },
});

const emit = defineEmits(["close", "sent"]);

const { t, te } = useI18n();

const emptyForm = () => ({ subject: "", body: "", mailbox_id: null });

const form = ref(emptyForm());
const sending = ref(false);
const error = ref(null);
// The page's check, replaced by the server's when it changed since the page loaded
const check = ref(null);
const confirmed = ref(false);

const applyCheck = (value) => {
    check.value = value;
    confirmed.value = false;
};

// An answer leaves from the mailbox the person last wrote to, or was last written from
const threadMailboxId = () => {
    const mails = [...(props.thread?.messages || [])].reverse();
    const last = (direction) =>
        mails.find(
            (mail) => mail.direction === direction && props.mailboxes.some((mailbox) => mailbox.id === mail.mailbox?.id),
        );
    return (last("inbound") || last("outbound"))?.mailbox.id;
};

watch(
    () => props.show,
    (show) => {
        if (!show) return;

        const defaultMailbox = props.mailboxes.find((mailbox) => mailbox.is_default) || props.mailboxes[0];
        form.value = { ...emptyForm(), mailbox_id: threadMailboxId() ?? defaultMailbox?.id ?? null };
        error.value = null;
        applyCheck(props.emailCheck);
    },
);

watch(() => props.emailCheck, applyCheck);

watch(confirmed, (value) => {
    if (value) error.value = null;
});

const recipientEmail = computed(() => props.contact?.subscriber?.email || props.contact?.email || "");

const recipientName = computed(() => {
    const { first_name, last_name } = props.contact?.subscriber || {};
    return `${first_name || ""} ${last_name || ""}`.trim();
});

// Replies to the chosen mailbox are not read, so they cannot appear in the conversation
const hasNoReplyInbox = computed(
    () => props.mailboxes.find((mailbox) => mailbox.id === form.value.mailbox_id)?.reply_enabled === false,
);

const warnings = computed(() => (check.value?.blocked ? [] : check.value?.warnings || []));

const blockedText = computed(() => {
    if (!check.value?.blocked) return "";
    const key = `crm.direct_mail.blocked.${check.value.reason}`;
    return check.value.message || (te(key) ? t(key) : t("crm.direct_mail.blocked.generic"));
});

const canSend = computed(
    () =>
        !sending.value &&
        !check.value?.blocked &&
        (!warnings.value.length || confirmed.value) &&
        Boolean(props.thread || form.value.subject.trim()) &&
        Boolean(form.value.body.trim()),
);

const close = () => {
    if (!sending.value) emit("close");
};

const showRefusal = (response) => {
    const data = response?.status === 422 ? response.data : null;

    if (data?.code === "recipient_blocked") {
        applyCheck({ blocked: true, reason: data.reason, message: data.message, warnings: [] });
    } else if (data?.code === "warnings_not_confirmed") {
        applyCheck({ blocked: false, reason: null, warnings: data.warnings });
    }
    // Next to the button too, as the notice may be scrolled away. Errors other than 422 carry
    // texts that are not written for the user.
    error.value = data?.message || t("crm.contacts.email_modal.error_default");
};

const sendEmail = async () => {
    if (!canSend.value) return;

    sending.value = true;
    error.value = null;

    try {
        const { data } = await axios.post(`/crm/contacts/${props.contact.id}/send-email`, {
            ...(props.thread ? { thread_id: props.thread.id } : { subject: form.value.subject.trim() }),
            body: form.value.body.trim(),
            mailbox_id: form.value.mailbox_id,
            ...(warnings.value.length ? { confirm_warnings: true } : {}),
        });
        emit("sent", data);
        emit("close");
    } catch (e) {
        showRefusal(e.response);
    } finally {
        sending.value = false;
    }
};
</script>

<template>
    <FormDialog
        :show="show"
        :title="thread ? $t('crm.direct_mail.reply') : $t('crm.contacts.email_modal.title')"
        max-width="2xl"
        :processing="sending"
        :processing-label="$t('crm.direct_mail.sending')"
        :submit-disabled="!canSend"
        :submit-label="$t('crm.contacts.email_modal.send_button')"
        :toast="error ? { message: error, success: false } : null"
        @close="close"
        @submit="sendEmail"
    >
        <div class="space-y-4">
            <p class="break-words text-sm text-slate-600 dark:text-slate-400">
                {{ $t("crm.contacts.email_modal.to") }}
                <span v-if="recipientName" class="font-medium text-slate-900 dark:text-white">{{ recipientName }}</span>
                &lt;{{ recipientEmail }}&gt;
            </p>

            <Notice v-if="check?.blocked" tone="danger">{{ blockedText }}</Notice>

            <Notice v-else-if="warnings.length" tone="warning">
                <ul class="list-disc space-y-0.5 pl-5">
                    <li v-for="code in warnings" :key="code">{{ $t(`crm.direct_mail.warning.${code}`) }}</li>
                </ul>
                <label class="mt-3 flex cursor-pointer items-start gap-3">
                    <input
                        v-model="confirmed"
                        type="checkbox"
                        class="mt-0.5 h-4 w-4 shrink-0 accent-indigo-600"
                        :disabled="sending"
                    />
                    <span class="min-w-0 font-medium">{{ $t("crm.direct_mail.confirm") }}</span>
                </label>
            </Notice>

            <!-- The hint also with a single mailbox, which has no list to choose from -->
            <div v-if="mailboxes.length > 1 || hasNoReplyInbox">
                <template v-if="mailboxes.length > 1">
                    <label for="crm-email-mailbox" :class="labelClass">{{ $t("crm.contacts.email_modal.mailbox") }}</label>
                    <select
                        id="crm-email-mailbox"
                        v-model="form.mailbox_id"
                        :class="fieldClass"
                        class="mt-1"
                        :disabled="sending"
                    >
                        <option v-for="mailbox in mailboxes" :key="mailbox.id" :value="mailbox.id">
                            {{ mailbox.name }} ({{ mailbox.from_email }})
                        </option>
                    </select>
                </template>
                <p v-if="hasNoReplyInbox" :class="hintClass">{{ $t("crm.direct_mail.no_reply_inbox") }}</p>
            </div>

            <div v-if="thread">
                <p :class="labelClass">{{ $t("crm.contacts.email_modal.subject") }}</p>
                <p class="mt-1 break-words text-sm text-slate-900 dark:text-white">{{ replySubject(thread) }}</p>
            </div>
            <div v-else>
                <label for="crm-email-subject" :class="labelClass">
                    {{ $t("crm.contacts.email_modal.subject") }}
                    <span aria-hidden="true" class="text-rose-700 dark:text-rose-300">*</span>
                </label>
                <input
                    id="crm-email-subject"
                    v-model="form.subject"
                    type="text"
                    maxlength="255"
                    required
                    :class="fieldClass"
                    class="mt-1"
                    :placeholder="$t('crm.contacts.email_modal.subject_placeholder')"
                    :disabled="sending"
                />
            </div>

            <div>
                <label for="crm-email-body" :class="labelClass">
                    {{ $t("crm.contacts.email_modal.body") }}
                    <span aria-hidden="true" class="text-rose-700 dark:text-rose-300">*</span>
                </label>
                <textarea
                    id="crm-email-body"
                    v-model="form.body"
                    rows="8"
                    required
                    :class="fieldClass"
                    class="mt-1"
                    :placeholder="$t('crm.contacts.email_modal.body_placeholder')"
                    :disabled="sending"
                ></textarea>
                <p :class="hintClass">{{ $t("crm.contacts.email_modal.plain_text_hint") }}</p>
            </div>
        </div>
    </FormDialog>
</template>
