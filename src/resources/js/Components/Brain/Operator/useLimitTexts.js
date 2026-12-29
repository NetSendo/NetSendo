import { computed } from "vue";
import { useI18n } from "vue-i18n";

/** The limits by what they are counted over, with their names; `used` is the key in today's use. */
export function useLimitTexts() {
    const { t, locale } = useI18n();

    const groups = computed(() => [
        {
            title: t("brain.operator.limits.daily"),
            fields: [
                { key: "daily_tasks", label: t("brain.operator.limits.daily_tasks"), used: "tasks" },
                { key: "daily_sends", label: t("brain.operator.limits.daily_sends"), used: "sends" },
                { key: "daily_changes", label: t("brain.operator.limits.daily_changes"), used: "changes" },
                { key: "daily_irreversible", label: t("brain.operator.limits.daily_irreversible"), used: "irreversible" },
            ],
        },
        {
            title: t("brain.operator.limits.message"),
            fields: [{ key: "recipients_per_message", label: t("brain.operator.limits.recipients_per_message") }],
        },
        {
            title: t("brain.operator.limits.task"),
            fields: [
                { key: "task_rounds", label: t("brain.operator.limits.task_rounds") },
                { key: "task_calls", label: t("brain.operator.limits.task_calls") },
                { key: "task_minutes", label: t("brain.operator.limits.task_minutes") },
                { key: "task_tokens", label: t("brain.operator.limits.task_tokens") },
            ],
        },
    ]);

    const number = (value) => new Intl.NumberFormat(locale.value).format(value);

    return { groups, number };
}
