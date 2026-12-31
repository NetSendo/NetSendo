<script setup>
import { useI18n } from "vue-i18n";

defineProps({ count: { type: Number, required: true } });

const emit = defineEmits(["close", "confirm"]);

const { t } = useI18n();
</script>

<template>
    <Teleport to="body">
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4">
            <div
                class="absolute inset-0 bg-black/50 backdrop-blur-sm"
                @click="emit('close')"
            ></div>
            <div class="relative w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl dark:border-slate-700 dark:bg-slate-800">
                <div class="mb-4 flex items-center gap-3">
                    <span class="flex h-12 w-12 items-center justify-center rounded-full bg-red-100 text-2xl dark:bg-red-900/30">🗑️</span>
                    <div>
                        <h3 class="text-lg font-bold text-slate-900 dark:text-white">
                            {{ t('brain.knowledge.bulk_delete_title') }}
                        </h3>
                        <p class="text-sm text-slate-500 dark:text-slate-400">
                            {{ t('brain.knowledge.bulk_delete_subtitle') }}
                        </p>
                    </div>
                </div>
                <p class="mb-6 text-sm text-slate-600 dark:text-slate-300">
                    {{ t('brain.knowledge.bulk_delete_confirm', { count: count }) }}
                </p>
                <div class="flex items-center justify-end gap-3">
                    <button
                        @click="emit('close')"
                        class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-medium text-slate-600 transition-colors hover:bg-slate-100 dark:border-slate-600 dark:text-slate-400 dark:hover:bg-slate-700"
                    >
                        {{ t('brain.knowledge.cancel') }}
                    </button>
                    <button
                        @click="emit('confirm')"
                        class="rounded-lg bg-red-500 px-4 py-2 text-sm font-medium text-white shadow-lg shadow-red-500/25 transition-all hover:bg-red-600 hover:shadow-xl"
                    >
                        {{ t('brain.knowledge.confirm_delete', { count: count }) }}
                    </button>
                </div>
            </div>
        </div>
    </Teleport>
</template>
