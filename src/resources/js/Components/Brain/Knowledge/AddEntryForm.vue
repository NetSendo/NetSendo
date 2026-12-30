<script setup>
import { reactive } from "vue";
import { useI18n } from "vue-i18n";
import { errorClass } from "@/Components/Ui/fieldClass";
import ContentCounter from "./ContentCounter.vue";
import EntryProjectField from "./EntryProjectField.vue";
import { TITLE_MAX_LENGTH, useContentLimit } from "./entry";

/** A new entry. The parent shows the form only while it is open, so it always starts empty. */
const props = defineProps({
    // key => name
    categories: { type: Object, required: true },
    withProject: { type: Boolean, required: true },
    projects: { type: Array, required: true },
    // The project chosen at the start
    projectId: { type: Number, default: null },
    saving: { type: Boolean, required: true },
    // Of the last save, as askKnowledge() gives it
    failure: { type: Object, default: null },
});

const emit = defineEmits(["submit"]);

const { t } = useI18n();
const contentLimit = useContentLimit();

const form = reactive({ category: "company", title: "", content: "", project_id: props.projectId });

const submit = () => {
    if (!form.title.trim() || !form.content.trim()) return;

    const { project_id, ...entry } = form;
    emit("submit", props.withProject ? { ...entry, project_id } : entry);
};
</script>

<template>
    <div class="mb-4 rounded-xl border border-cyan-200 bg-cyan-50/50 p-4 dark:border-cyan-800/50 dark:bg-cyan-900/10">
        <div class="space-y-3">
            <div class="grid gap-3 sm:grid-cols-2">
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
                        :placeholder="t('brain.knowledge.title_placeholder')"
                    />
                    <p v-if="failure?.fields.title" :class="errorClass">{{ failure.fields.title }}</p>
                </div>
                <EntryProjectField
                    v-if="withProject"
                    v-model="form.project_id"
                    :projects="projects"
                    :error="failure?.fields.project_id"
                />
            </div>
            <div>
                <label class="mb-1 block text-xs font-medium text-slate-600 dark:text-slate-400">{{ t("brain.knowledge.content") }}</label>
                <textarea
                    v-model="form.content"
                    rows="3"
                    :maxlength="contentLimit"
                    class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-700 dark:text-white"
                    :placeholder="t('brain.knowledge.content_placeholder')"
                ></textarea>
                <div class="mt-1 flex items-center justify-between">
                    <span class="text-xs text-slate-400 dark:text-slate-500">{{ t("brain.knowledge.content_help") }}</span>
                    <ContentCounter :length="form.content.length" :max="contentLimit" />
                </div>
                <p v-if="failure?.fields.content" :class="errorClass">{{ failure.fields.content }}</p>
            </div>
            <p v-if="failure?.message" role="alert" :class="errorClass">{{ failure.message }}</p>
            <button
                @click="submit"
                :disabled="saving || !form.title.trim() || !form.content.trim()"
                class="rounded-lg bg-cyan-500 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-cyan-600 disabled:opacity-50"
            >
                {{ saving ? t("brain.knowledge.saving") : t("brain.knowledge.save") }}
            </button>
        </div>
    </div>
</template>
