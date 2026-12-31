<script setup>
import { computed, reactive } from "vue";
import { router } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import DangerButton from "@/Components/DangerButton.vue";
import GoldNotice from "@/Components/License/GoldNotice.vue";
import PrimaryButton from "@/Components/PrimaryButton.vue";
import SecondaryButton from "@/Components/SecondaryButton.vue";
import FormDialog from "@/Components/Ui/FormDialog.vue";
import Notice from "@/Components/Ui/Notice.vue";
import Panel from "@/Components/Ui/Panel.vue";
import { useLicense } from "@/Composables/useLicense";
import ProjectAutonomy from "./ProjectAutonomy.vue";
import ProjectForm from "./ProjectForm.vue";
import { askProjects } from "./requests";
import { useProjectForm } from "./useProjectForm";

/** The first tab of a project: its form, background work, archiving and deleting. */
const props = defineProps({
    project: { type: Object, required: true },
    mailboxes: { type: Array, required: true },
    brands: { type: Array, required: true },
    // Whether an archive request of the page is running
    archiving: { type: Boolean, default: false },
});

const emit = defineEmits(["changed", "notify", "archive"]);

const { t } = useI18n();
const { can } = useLicense();
const { form, errors, failure, processing, fill, save } = useProjectForm(t);

// Only here and after a save: other changes of the project must not wipe what is being typed
fill(props.project, props);

const submit = async () => {
    const saved = await save(props.project.id);
    if (!saved) return;

    fill(saved, props);
    emit("changed");
    emit("notify", t("brain.projects.notes.saved"));
};

const deleting = reactive({ show: false, knowledge: "share", processing: false, failure: "" });

const choices = computed(() => [
    { value: "share", label: t("brain.projects.delete.share"), hint: t("brain.projects.delete.share_hint") },
    { value: "delete", label: t("brain.projects.delete.remove"), hint: t("brain.projects.delete.remove_hint") },
]);

const askToDelete = () => Object.assign(deleting, { show: true, knowledge: "share", failure: "" });

const destroy = async () => {
    if (deleting.processing) return;

    deleting.processing = true;
    deleting.failure = "";

    const { failure: refused } = await askProjects(
        window.axios.delete(route("brain.api.projects.destroy", props.project.id), {
            data: { knowledge: deleting.knowledge },
        }),
        t,
    );

    deleting.processing = false;
    if (refused) {
        deleting.failure = refused.fields.knowledge ?? refused.message;
        return;
    }

    deleting.show = false;
    router.visit(route("brain.projects.index"), { replace: true });
};
</script>

<template>
    <div class="grid grid-cols-1 gap-4">
        <Panel :title="t('brain.projects.tabs.profile')">
            <form @submit.prevent="submit">
                <!-- Closed while a save runs: its answer replaces what is in the fields -->
                <fieldset
                    :disabled="processing"
                    :aria-label="t('brain.projects.tabs.profile')"
                    class="min-w-0 transition-opacity disabled:opacity-60"
                >
                    <ProjectForm :form="form" :errors="errors" :mailboxes="mailboxes" :brands="brands" />
                </fieldset>
                <Notice v-if="failure" tone="danger" class="mt-5">{{ failure }}</Notice>
                <div class="mt-5 flex justify-end">
                    <PrimaryButton type="submit" :disabled="processing">
                        {{ processing ? t("common.saving") : t("common.save") }}
                    </PrimaryButton>
                </div>
            </form>
        </Panel>

        <Panel v-if="!project.archived" :title="t('brain.projects.autonomous.title')">
            <ProjectAutonomy
                :project="project"
                @changed="emit('changed')"
                @notify="(...note) => emit('notify', ...note)"
            />
            <p class="mt-2 max-w-2xl text-sm text-slate-600 dark:text-slate-400">{{ t("brain.projects.autonomous.hint") }}</p>
            <GoldNotice
                v-if="!can('brain_autonomy')"
                class="mt-4"
                feature="brain_autonomy"
                :message="t('brain.projects.autonomous.locked')"
            />
        </Panel>

        <Panel :title="t('brain.projects.end.title')">
            <div class="divide-y divide-slate-200 dark:divide-slate-700/60">
                <div v-if="!project.archived" class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 pb-4">
                    <p class="min-w-0 flex-1 basis-72 text-sm text-slate-600 dark:text-slate-400">{{ t("brain.projects.end.archive_text") }}</p>
                    <SecondaryButton :disabled="archiving" @click="emit('archive', true)">{{ t("brain.projects.end.archive") }}</SecondaryButton>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3" :class="project.archived ? '' : 'pt-4'">
                    <p class="min-w-0 flex-1 basis-72 text-sm text-slate-600 dark:text-slate-400">{{ t("brain.projects.end.delete_text") }}</p>
                    <DangerButton type="button" @click="askToDelete">{{ t("brain.projects.delete.submit") }}</DangerButton>
                </div>
            </div>
        </Panel>

        <FormDialog
            :show="deleting.show"
            danger
            max-width="lg"
            :title="t('brain.projects.delete.title')"
            :processing="deleting.processing"
            :submit-label="t('brain.projects.delete.submit')"
            :processing-label="t('common.deleting')"
            :toast="deleting.failure ? { message: deleting.failure, success: false } : null"
            @close="deleting.show = false"
            @submit="destroy"
        >
            <p class="wrap-anywhere text-sm font-medium text-slate-900 dark:text-white">{{ project.name }}</p>
            <p class="mt-2 text-sm text-slate-600 dark:text-slate-400">{{ t("brain.projects.delete.text") }}</p>

            <fieldset class="mt-5">
                <legend class="text-sm font-medium tabular-nums text-slate-800 dark:text-slate-200">
                    {{ t("brain.projects.delete.knowledge", { count: project.counts.knowledge }) }}
                </legend>
                <div class="mt-2 grid grid-cols-1 gap-2">
                    <label
                        v-for="choice in choices"
                        :key="choice.value"
                        class="flex cursor-pointer items-start gap-3 rounded-xl border p-3"
                        :class="
                            deleting.knowledge === choice.value
                                ? 'border-indigo-500 bg-indigo-50 dark:bg-indigo-500/10'
                                : 'border-slate-300 dark:border-slate-600'
                        "
                    >
                        <input
                            v-model="deleting.knowledge"
                            type="radio"
                            name="project-knowledge"
                            :value="choice.value"
                            class="mt-0.5 h-4 w-4 shrink-0 accent-indigo-600"
                        />
                        <span class="min-w-0 text-sm">
                            <span class="block font-medium text-slate-900 dark:text-white">{{ choice.label }}</span>
                            <span class="mt-0.5 block text-slate-600 dark:text-slate-400">{{ choice.hint }}</span>
                        </span>
                    </label>
                </div>
            </fieldset>
        </FormDialog>
    </div>
</template>
