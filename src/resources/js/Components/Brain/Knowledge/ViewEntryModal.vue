<script setup>
import { useI18n } from "vue-i18n";
import { categoryColor } from "./entry";

defineProps({
    entry: { type: Object, required: true },
    // key => name
    categories: { type: Object, required: true },
});

const emit = defineEmits(["close", "edit"]);

const { t } = useI18n();
</script>

<template>
    <Teleport to="body">
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4">
            <div
                class="absolute inset-0 bg-black/50 backdrop-blur-sm"
                @click="emit('close')"
            ></div>
            <div class="relative w-full max-w-2xl max-h-[85vh] overflow-y-auto rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl dark:border-slate-700 dark:bg-slate-800">
                <!-- Header -->
                <div class="mb-4 flex items-start justify-between">
                    <div class="flex-1 pr-4">
                        <h3 class="text-lg font-bold text-slate-900 dark:text-white">
                            {{ entry.title }}
                        </h3>
                        <span
                            class="mt-1 inline-block rounded-full px-2 py-0.5 text-xs font-medium"
                            :class="categoryColor(entry.category)"
                        >
                            {{ categories[entry.category] || entry.category }}
                        </span>
                    </div>
                    <button
                        @click="emit('close')"
                        class="rounded-lg p-1.5 text-slate-400 transition-colors hover:bg-slate-100 hover:text-slate-600 dark:hover:bg-slate-700 dark:hover:text-slate-300"
                    >
                        ✕
                    </button>
                </div>

                <!-- Content -->
                <div class="mb-4 rounded-lg border border-slate-100 bg-slate-50/50 p-4 dark:border-slate-700 dark:bg-slate-700/30">
                    <p class="whitespace-pre-wrap text-sm leading-relaxed text-slate-700 dark:text-slate-300">
                        {{ entry.content }}
                    </p>
                </div>

                <!-- Metadata -->
                <div class="grid grid-cols-2 gap-3 rounded-lg border border-slate-100 bg-slate-50/30 p-3 text-xs text-slate-500 dark:border-slate-700 dark:bg-slate-700/20 dark:text-slate-400 sm:grid-cols-4">
                    <div>
                        <span class="block font-medium text-slate-400 dark:text-slate-500">
                            {{ t("brain.knowledge.meta_source") }}
                        </span>
                        {{ entry.source || "—" }}
                    </div>
                    <div>
                        <span class="block font-medium text-slate-400 dark:text-slate-500">
                            {{ t("brain.knowledge.meta_confidence") }}
                        </span>
                        {{ entry.confidence != null ? Math.round(entry.confidence * 100) + "%" : "—" }}
                    </div>
                    <div>
                        <span class="block font-medium text-slate-400 dark:text-slate-500">
                            {{ t("brain.knowledge.meta_usage") }}
                        </span>
                        {{ entry.usage_count || 0 }}
                    </div>
                    <div>
                        <span class="block font-medium text-slate-400 dark:text-slate-500">
                            {{ t("brain.knowledge.meta_status") }}
                        </span>
                        <span :class="entry.is_active ? 'text-green-500' : 'text-slate-400'">
                            {{ entry.is_active ? t("brain.knowledge.active") : t("brain.knowledge.inactive") }}
                        </span>
                    </div>
                </div>

                <!-- Actions -->
                <div class="mt-4 flex justify-end gap-2">
                    <button
                        @click="emit('edit')"
                        class="rounded-lg bg-gradient-to-r from-cyan-500 to-blue-600 px-4 py-2 text-sm font-medium text-white shadow-lg shadow-cyan-500/25 transition-all hover:shadow-xl hover:shadow-cyan-500/30"
                    >
                        ✏️ {{ t("brain.knowledge.edit") }}
                    </button>
                    <button
                        @click="emit('close')"
                        class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-medium text-slate-600 transition-colors hover:bg-slate-50 dark:border-slate-600 dark:text-slate-400 dark:hover:bg-slate-700"
                    >
                        {{ t("brain.knowledge.close") }}
                    </button>
                </div>
            </div>
        </div>
    </Teleport>
</template>
