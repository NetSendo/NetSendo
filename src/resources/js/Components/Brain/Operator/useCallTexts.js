import { computed } from "vue";
import { useI18n } from "vue-i18n";

/** The words for what the server says of a tool call in its own terms. */
export function useCallTexts() {
    const { t, locale } = useI18n();

    const levels = computed(() => ({
        read: t("brain.tools.levels.read"),
        write: t("brain.tools.levels.write"),
        send: t("brain.tools.levels.send"),
        destructive: t("brain.tools.levels.destructive"),
    }));

    const outcomes = computed(() => ({
        pending: { tone: "warning", label: t("brain.operator.outcomes.pending") },
        auto: { tone: "success", label: t("brain.operator.outcomes.auto") },
        approved: { tone: "success", label: t("brain.operator.outcomes.approved") },
        rejected: { tone: "neutral", label: t("brain.operator.outcomes.rejected") },
        refused: { tone: "danger", label: t("brain.operator.outcomes.refused") },
        expired: { tone: "neutral", label: t("brain.operator.outcomes.expired") },
        dry_run: { tone: "info", label: t("brain.operator.outcomes.dry_run") },
    }));

    const refusals = computed(() => ({
        unknown_tool: t("brain.operator.refusals.unknown_tool"),
        bad_arguments: t("brain.operator.refusals.bad_arguments"),
        stopped: t("brain.operator.refusals.stopped"),
        tool_off: t("brain.operator.refusals.tool_off"),
        tool_changed: t("brain.operator.refusals.tool_changed"),
        task_limit: t("brain.operator.refusals.task_limit"),
        daily_limit: t("brain.operator.refusals.daily_limit"),
        too_many_recipients: t("brain.operator.refusals.too_many_recipients"),
        recipient_blocked: t("brain.operator.refusals.recipient_blocked"),
        task_ended: t("brain.operator.refusals.task_ended"),
        arguments_gone: t("brain.operator.refusals.arguments_gone"),
    }));

    const refusalText = (reason) => refusals.value[reason] ?? t("brain.operator.refusals.other");

    const when = (iso) =>
        new Intl.DateTimeFormat(locale.value, { dateStyle: "medium", timeStyle: "short" }).format(new Date(iso));

    return { levels, outcomes, refusalText, when };
}
