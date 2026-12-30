<script setup>
import { reactive } from "vue";
import { useI18n } from "vue-i18n";
import { errorClass } from "@/Components/Ui/fieldClass";
import ContentCounter from "./ContentCounter.vue";
import EntryProjectField from "./EntryProjectField.vue";
import { TITLE_MAX_LENGTH, useContentLimit } from "./entry";

/** The form of one entry. The parent makes a new one for each entry it opens. */
const props = defineProps({
    entry: { type: Object, required: true },
    // key => name
    categories: { type: Object, required: true },
    withProject: { type: Boolean, required: true },
    projects: { type: Array, required: true },
    saving: { type: Boolean, required: true },
    // Of the last save, as askKnowledge() gives it
    failure: { type: Object, default: null },
});

const emit = defineEmits(["close", "submit"]);

const { t } = useI18n();
const contentLimit = useContentLimit();

const project = props.entry.project_id == null ? null : { id: props.entry.project_id, name: props.entry.project_name };

const form = reactive({
    category: props.entry.category,
    title: props.entry.title,
    content: props.entry.content,
    project_id: project?.id ?? null,
});

const submit = () => {
    if (!form.title.trim() || !form.content.trim()) return;

    const { project_id, ...entry } = form;
    const moved = project_id !== (project?.id ?? null);
    emit("submit", moved ? { ...entry, project_id } : entry);
};
</script>

<template>
    <Teleport to="body">
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4">
            <div class="absolute inset-0 bg-black/50 backdrop-blur-sm" @click="emit('close')"></div>
            <div
                class="relative w-full max-w-2xl max-h-[85vh] overflow-y-auto rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl dark:border-slate-700 dark:bg-slate-800"
            >
                <div class="mb-4 flex items-center justify-between">
                    <h3 class="text-lg font-bold text-slate-900 dark:text-white">✏️ {{ t("brain.knowledge.edit_title") }}</h3>
                    <button
                        @click="emit('close')"
                        class="rounded-lg p-1.5 text-slate-400 transition-colors hover:bg-slate-100 hover:text-slate-600 dark:hover:bg-slate-700 dark:hover:text-slate-300"
                    >
                        ✕
                    </button>
                </div>

                <div class="space-y-4">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-xs font-medium text-slate-600 dark:text-slate-400">{{ t("brain.knowledge.category") }}</label>
                            <select
                                v-model="form.category"
                                class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-700 dark:text-white"
                            >
                                <option v-for="(label, key) in categories" :key="key" :value="key">{{ label }}</option>
                            </select>
                            <p v-if="failure?.fields.category" :class="errorClass">{{ failure.fields.category }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-slate-600 dark:text-slate-400">{{ t("brain.knowledge.entry_title") }}</label>
                            <input
                                v-model="form.title"
                                type="text"
                                :maxlength="TITLE_MAX_LENGTH"
                                class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-700 dark:text-white"
                            />
                            <p v-if="failure?.fields.title" :class="errorClass">{{ failure.fields.title }}</p>
                        </div>
                        <EntryProjectField
                            v-if="withProject"
                            v-model="form.project_id"
                            :projects="projects"
                            :current="project"
                            :error="failure?.fields.project_id"
                        />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600 dark:text-slate-400">{{ t("brain.knowledge.content") }}</label>
                        <textarea
                            v-model="form.content"
                            rows="8"
                            :maxlength="contentLimit"
                            class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-700 dark:text-white"
                        ></textarea>
                        <div class="mt-1 flex justify-end">
                            <ContentCounter :length="form.content.length" :max="contentLimit" />
                        </div>
                        <p v-if="failure?.fields.content" :class="errorClass">{{ failure.fields.content }}</p>
                    </div>
                    <p v-if="failure?.message" role="alert" :class="errorClass">{{ failure.message }}</p>
                </div>

                <div class="mt-4 flex justify-end gap-2">
                    <button
                        @click="emit('close')"
                        class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-medium text-slate-600 transition-colors hover:bg-slate-50 dark:border-slate-600 dark:text-slate-400 dark:hover:bg-slate-700"
                    >
                        {{ t("brain.knowledge.cancel") }}
                    </button>
                    <button
                        @click="submit"
                        :disabled="saving || !form.title.trim() || !form.content.trim()"
                        class="rounded-lg bg-gradient-to-r from-cyan-500 to-blue-600 px-4 py-2 text-sm font-medium text-white shadow-lg shadow-cyan-500/25 transition-all hover:shadow-xl hover:shadow-cyan-500/30 disabled:opacity-50"
                    >
                        {{ saving ? t("brain.knowledge.saving") : t("brain.knowledge.save_changes") }}
                    </button>
                </div>
            </div>
        </div>
    </Teleport>
</template>
