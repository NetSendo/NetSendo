<script setup>
import { ref, watch } from "vue";
import axios from "axios";
import Switch from "@/Components/Ui/Switch.vue";
import { errorClass, hintClass } from "@/Components/Ui/fieldClass";
import { useDateTime } from "@/Composables/useDateTime";

/**
 * The "do not write 1:1" flag of a person, saved in place. It only warns whoever writes
 * from the CRM card; list subscriptions stay as they are.
 */
const props = defineProps({
    // { id, do_not_contact_at }
    subscriber: { type: Object, required: true },
});

const emit = defineEmits(["changed"]);

const { formatDate, formatTime } = useDateTime();

const enabled = ref(Boolean(props.subscriber.do_not_contact_at));
const since = ref(props.subscriber.do_not_contact_at);
const saving = ref(false);
const failed = ref(false);

watch(
    () => props.subscriber.do_not_contact_at,
    (value) => {
        since.value = value;
        enabled.value = Boolean(value);
    },
);

const sinceText = (date) =>
    `${formatDate(date, null, { day: "2-digit", month: "2-digit" })}, ${formatTime(date)}`;

const save = async (value) => {
    if (saving.value) return;

    saving.value = true;
    failed.value = false;
    enabled.value = value;

    try {
        const { data } = await axios.post(route("subscribers.do-not-contact", props.subscriber.id), {
            enabled: value,
        });
        enabled.value = data.do_not_contact;
        since.value = data.do_not_contact_at;
        emit("changed", data);
    } catch {
        enabled.value = !value;
        failed.value = true;
    } finally {
        saving.value = false;
    }
};
</script>

<template>
    <div>
        <div class="flex items-center justify-between gap-4">
            <span class="min-w-0 text-sm font-medium text-slate-800 dark:text-slate-200">
                {{ $t("crm.direct_mail.dnc.label") }}
            </span>
            <Switch
                :model-value="enabled"
                :label="$t('crm.direct_mail.dnc.label')"
                :disabled="saving"
                @update:model-value="save"
            />
        </div>
        <p :class="hintClass">{{ $t("crm.direct_mail.dnc.hint") }}</p>
        <p v-if="enabled && since" :class="hintClass" class="tabular-nums">
            {{ $t("crm.direct_mail.dnc.since", { date: sinceText(since) }) }}
        </p>
        <p v-if="failed" role="alert" :class="errorClass">{{ $t("crm.direct_mail.dnc.failed") }}</p>
    </div>
</template>
