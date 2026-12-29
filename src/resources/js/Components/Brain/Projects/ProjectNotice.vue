<script setup>
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import Notice from "@/Components/Ui/Notice.vue";

/** What Brain decided about the project of a message, above its answer, with the one thing to do about it. */
const props = defineProps({
    // The `project` of a chat answer. The page adds `used` once the action was taken
    project: { type: Object, required: true },
    disabled: { type: Boolean, default: false },
});

const emit = defineEmits([
    // The owner wants to choose a project
    "change",
    // id of the project to work in
    "choose",
]);

const { t } = useI18n();

const action = computed(() => {
    const { notice, other, used } = props.project;

    if (used) return null;
    if (notice === "adopted" || notice === "inherited") {
        return { label: t("brain.projects.chat.change"), run: () => emit("change") };
    }
    if (notice === "moved" && other?.id) {
        return { label: t("brain.projects.chat.go_back"), run: () => emit("choose", other.id) };
    }
    if (notice === "hint" && other?.id) {
        return { label: t("brain.projects.chat.switch"), run: () => emit("choose", other.id) };
    }

    return null;
});
</script>

<template>
    <Notice>
        <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
            <p class="min-w-0 break-words">{{ project.notice_text }}</p>
            <button
                v-if="action"
                type="button"
                :disabled="disabled"
                class="rounded font-medium text-indigo-700 underline underline-offset-2 hover:text-indigo-600 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-500 disabled:cursor-not-allowed disabled:opacity-60 dark:text-indigo-300 dark:hover:text-indigo-200"
                @click="action.run"
            >
                {{ action.label }}
            </button>
        </div>
    </Notice>
</template>
