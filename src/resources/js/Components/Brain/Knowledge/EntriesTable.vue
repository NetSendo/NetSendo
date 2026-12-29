<script setup>
import { useI18n } from "vue-i18n";
import EntryProject from "./EntryProject.vue";
import { categoryColor } from "./entry";

defineProps({
    entries: { type: Array, required: true },
    // key => name
    categories: { type: Object, required: true },
    // Set of ids
    selectedIds: { type: Object, required: true },
    allSelected: { type: Boolean, required: true },
    // Whether the rows say which project they belong to
    withProject: { type: Boolean, required: true },
    // The active ones: [{ id, name }]
    projects: { type: Array, required: true },
    emptyText: { type: String, required: true },
});

const emit = defineEmits(["toggle-all", "toggle", "toggle-active", "view", "edit", "delete"]);

const { t } = useI18n();
</script>

<template>
    <!-- The room for one more column depends on the menu beside the page too, so on this element's own width -->
    <div class="overflow-x-auto" :class="{ '@container': withProject }">
        <table v-if="entries.length" class="w-full text-sm">
            <thead>
                <tr class="border-b border-slate-200 dark:border-slate-700">
                    <th class="pb-2 pr-2 text-left">
                        <input
                            type="checkbox"
                            :checked="allSelected"
                            @change="emit('toggle-all')"
                            class="h-4 w-4 rounded border-slate-300 text-cyan-500 focus:ring-cyan-500 dark:border-slate-600 dark:bg-slate-700"
                        />
                    </th>
                    <th class="pb-2 text-left text-xs font-medium uppercase tracking-wider text-slate-400">
                        {{ t("brain.knowledge.col_title") }}
                    </th>
                    <th
                        v-if="withProject"
                        class="hidden pb-2 pr-4 text-left text-xs font-medium uppercase tracking-wider text-slate-400 @3xl:table-cell"
                    >
                        {{ t("brain.projects.project") }}
                    </th>
                    <th class="pb-2 text-left text-xs font-medium uppercase tracking-wider text-slate-400">
                        {{ t("brain.knowledge.col_category") }}
                    </th>
                    <th class="pb-2 text-center text-xs font-medium uppercase tracking-wider text-slate-400">
                        {{ t("brain.knowledge.col_active") }}
                    </th>
                    <th class="pb-2 text-right text-xs font-medium uppercase tracking-wider text-slate-400">
                        {{ t("brain.knowledge.col_actions") }}
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr
                    v-for="entry in entries"
                    :key="entry.id"
                    class="border-b border-slate-100 dark:border-slate-700/50"
                >
                    <td class="py-3 pr-2">
                        <input
                            type="checkbox"
                            :checked="selectedIds.has(entry.id)"
                            @change="emit('toggle', entry.id)"
                            class="h-4 w-4 rounded border-slate-300 text-cyan-500 focus:ring-cyan-500 dark:border-slate-600 dark:bg-slate-700"
                        />
                    </td>
                    <td class="py-3 pr-4">
                        <p class="font-medium text-slate-900 dark:text-white">
                            {{ entry.title }}
                        </p>
                        <p class="mt-0.5 truncate text-xs text-slate-400 max-w-xs">
                            {{ entry.content?.substring(0, 80) }}{{ entry.content?.length > 80 ? "..." : "" }}
                        </p>
                        <!-- Where the column does not fit -->
                        <EntryProject v-if="withProject" :entry="entry" :projects="projects" class="mt-1 @3xl:hidden" />
                    </td>
                    <td v-if="withProject" class="hidden py-3 pr-4 @3xl:table-cell">
                        <EntryProject :entry="entry" :projects="projects" />
                    </td>
                    <td class="py-3">
                        <span
                            class="rounded-full px-2 py-0.5 text-xs font-medium"
                            :class="categoryColor(entry.category)"
                        >
                            {{ categories[entry.category] || entry.category }}
                        </span>
                    </td>
                    <td class="py-3 text-center">
                        <button
                            @click="emit('toggle-active', entry)"
                            class="text-lg transition-colors"
                            :class="{
                                'text-green-500': entry.is_active,
                                'text-slate-300 dark:text-slate-600':
                                    !entry.is_active,
                            }"
                        >
                            {{ entry.is_active ? "●" : "○" }}
                        </button>
                    </td>
                    <td class="py-3 text-right">
                        <div class="flex items-center justify-end gap-1">
                            <button
                                @click="emit('view', entry)"
                                class="rounded-lg px-2 py-1 text-xs text-slate-500 transition-colors hover:bg-slate-100 dark:text-slate-400 dark:hover:bg-slate-700"
                                :title="t('brain.knowledge.view')"
                            >
                                👁
                            </button>
                            <button
                                @click="emit('edit', entry)"
                                class="rounded-lg px-2 py-1 text-xs text-cyan-500 transition-colors hover:bg-cyan-50 dark:hover:bg-cyan-900/20"
                                :title="t('brain.knowledge.edit')"
                            >
                                ✏️
                            </button>
                            <button
                                @click="emit('delete', entry.id)"
                                class="rounded-lg px-2 py-1 text-xs text-red-500 transition-colors hover:bg-red-50 dark:hover:bg-red-900/20"
                            >
                                {{ t("brain.knowledge.delete") }}
                            </button>
                        </div>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-else class="py-8 text-center text-sm text-slate-400">
            {{ emptyText }}
        </p>
    </div>
</template>
