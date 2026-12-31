<script setup>
import { computed, ref, useId, watch } from "vue";
import { useI18n } from "vue-i18n";
import SearchField from "@/Components/Ui/SearchField.vue";
import StatusPill from "@/Components/Ui/StatusPill.vue";

/**
 * A checklist with a search field: which of these belong to the project. What another project
 * holds shows that project's name and moves here when it is ticked and saved.
 */
const props = defineProps({
    title: { type: String, required: true },
    hint: { type: String, default: "" },
    // [{ id, name, detail, project, default?, group? }]: `project` holds it now, `group` is a word
    // that tells options of several kinds apart
    options: { type: Array, required: true },
    // Ids of what is ticked
    modelValue: { type: Array, required: true },
    // Ids of what was ticked for the owner and is not saved yet
    suggested: { type: Array, default: () => [] },
    // Whether an option may belong to several projects, so that ticking it moves nothing
    shared: { type: Boolean, default: false },
});

const emit = defineEmits(["update:modelValue"]);

const { t } = useI18n();
const titleId = useId();
const search = ref("");

// "ł" is a letter of its own and not an l with a mark
const fold = (text) => text.toLowerCase().normalize("NFD").replace(/\p{M}/gu, "").replaceAll("ł", "l");

const ticked = computed(() => new Set(props.modelValue));

// The ticked ones stand first, but only as they were when the options came: a line must not
// jump away from under the finger that ticks it
const leading = ref(new Set());

watch(
    () => props.options,
    () => (leading.value = new Set(props.modelValue)),
    { immediate: true },
);

const ordered = computed(() => [
    ...props.options.filter(({ id }) => leading.value.has(id)),
    ...props.options.filter(({ id }) => !leading.value.has(id)),
]);

const shown = computed(() => {
    const words = fold(search.value).split(/\s+/).filter(Boolean);

    return ordered.value.filter((option) => {
        const text = fold([option.name, option.detail, option.project, option.group].filter(Boolean).join(" "));

        return words.every((word) => text.includes(word));
    });
});

const tickedCount = computed(() => props.options.filter(({ id }) => ticked.value.has(id)).length);

const holderOf = ({ id, project }) => {
    if (!project) return "";
    if (props.shared) return t("brain.projects.resources.also", { name: project });

    return ticked.value.has(id)
        ? t("brain.projects.resources.moves", { name: project })
        : t("brain.projects.resources.held", { name: project });
};

const toggle = (id) =>
    emit("update:modelValue", ticked.value.has(id) ? props.modelValue.filter((other) => other !== id) : [...props.modelValue, id]);
</script>

<template>
    <div role="group" :aria-labelledby="titleId" class="flex min-w-0 flex-col">
        <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
            <h3 :id="titleId" class="text-sm font-semibold text-slate-900 dark:text-white">{{ title }}</h3>
            <span aria-live="polite" class="text-xs tabular-nums text-slate-600 dark:text-slate-400">
                {{ t("brain.projects.resources.ticked", { count: tickedCount, total: options.length }) }}
            </span>
        </div>
        <p v-if="hint" class="mt-1 text-sm text-slate-600 dark:text-slate-400">{{ hint }}</p>

        <!-- Enter in the search must not send the form around the picker -->
        <div class="mt-3 flex" @keydown.enter.prevent>
            <SearchField v-model="search" :placeholder="t('brain.projects.resources.search', { what: title })" />
        </div>

        <!-- `relative` keeps the hidden texts of the lines inside the part that scrolls -->
        <ul
            v-if="shown.length"
            class="relative mt-3 max-h-96 divide-y divide-slate-200 overflow-y-auto overscroll-contain rounded-xl border border-slate-200 dark:divide-slate-700/60 dark:border-slate-700/60"
        >
            <li v-for="option in shown" :key="option.id">
                <label
                    class="flex cursor-pointer items-start gap-3 px-3 py-2.5 transition-colors hover:bg-slate-50 has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:-outline-offset-2 has-[:focus-visible]:outline-indigo-500 has-[:disabled]:cursor-not-allowed dark:hover:bg-slate-700/40"
                >
                    <input
                        type="checkbox"
                        :checked="ticked.has(option.id)"
                        class="mt-0.5 h-4 w-4 shrink-0 accent-indigo-600 focus:outline-none"
                        @change="toggle(option.id)"
                    />
                    <span class="min-w-0 flex-1 text-sm">
                        <span class="flex flex-wrap items-center gap-x-2 gap-y-1">
                            <span class="min-w-0 wrap-anywhere font-medium text-slate-900 dark:text-white">{{ option.name }}</span>
                            <StatusPill v-if="suggested.includes(option.id)" tone="info">{{ t("brain.projects.resources.suggested") }}</StatusPill>
                            <StatusPill v-if="option.default">{{ t("brain.projects.resources.default") }}</StatusPill>
                        </span>
                        <span v-if="option.group || option.detail" class="mt-0.5 block wrap-anywhere tabular-nums text-slate-600 dark:text-slate-400">
                            {{ [option.group, option.detail].filter(Boolean).join(" · ") }}
                        </span>
                        <span
                            v-if="option.project"
                            class="mt-0.5 block wrap-anywhere"
                            :class="!shared && ticked.has(option.id) ? 'font-medium text-amber-800 dark:text-amber-200' : 'text-slate-600 dark:text-slate-400'"
                        >
                            {{ holderOf(option) }}
                        </span>
                    </span>
                </label>
            </li>
        </ul>
        <p v-else role="status" class="mt-3 rounded-xl border border-slate-200 px-3 py-6 text-center text-sm text-slate-600 dark:border-slate-700/60 dark:text-slate-400">
            {{ t("brain.projects.resources.none_found") }}
        </p>
    </div>
</template>
