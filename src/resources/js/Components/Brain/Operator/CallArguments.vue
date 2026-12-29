<script setup>
import { computed, reactive } from "vue";
import { useI18n } from "vue-i18n";

/**
 * Everything a call passes to its tool, name by name. The model wrote it, maybe after reading a
 * mail or a page from outside: it is only ever printed as text.
 */
const props = defineProps({
    // { name: value }, or null when it is no longer stored
    values: { type: Object, default: null },
});

const { t } = useI18n();

const FOLD_FROM = 300;

const unfolded = reactive({});

const rows = computed(() =>
    Object.entries(props.values ?? {}).map(([name, value]) => {
        const text = typeof value === "string" ? value : JSON.stringify(value, null, 2);

        return { name, text, long: text.length > FOLD_FROM };
    }),
);
</script>

<template>
    <p v-if="values === null" class="text-sm text-slate-600 dark:text-slate-400">
        {{ t("brain.operator.call.arguments_gone") }}
    </p>
    <p v-else-if="rows.length === 0" class="text-sm text-slate-600 dark:text-slate-400">
        {{ t("brain.operator.call.no_arguments") }}
    </p>
    <dl v-else class="space-y-3 text-sm">
        <div v-for="row in rows" :key="row.name" class="min-w-0">
            <dt class="wrap-anywhere font-mono text-xs text-slate-600 dark:text-slate-400">{{ row.name }}</dt>
            <dd class="mt-0.5 whitespace-pre-wrap wrap-anywhere text-slate-900 dark:text-white">
                <template v-if="row.text === ''">
                    <span class="text-slate-600 dark:text-slate-400">{{ t("brain.operator.call.empty_value") }}</span>
                </template>
                <template v-else-if="row.long && !unfolded[row.name]">{{ row.text.slice(0, FOLD_FROM) }}…</template>
                <template v-else>{{ row.text }}</template>
            </dd>
            <dd v-if="row.long">
                <button
                    type="button"
                    :aria-expanded="!!unfolded[row.name]"
                    class="mt-1 text-sm font-medium text-indigo-600 hover:text-indigo-500 dark:text-indigo-400 dark:hover:text-indigo-300"
                    @click="unfolded[row.name] = !unfolded[row.name]"
                >
                    <template v-if="unfolded[row.name]">{{ t("brain.operator.call.show_less") }}</template>
                    <template v-else>{{ t("brain.operator.call.show_all", { count: row.text.length }) }}</template>
                </button>
            </dd>
        </div>
    </dl>
</template>
