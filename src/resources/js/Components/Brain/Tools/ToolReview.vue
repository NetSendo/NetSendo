<script setup>
import { computed, nextTick, onMounted, reactive, ref } from "vue";
import { useI18n } from "vue-i18n";
import PrimaryButton from "@/Components/PrimaryButton.vue";
import SecondaryButton from "@/Components/SecondaryButton.vue";
import Panel from "@/Components/Ui/Panel.vue";
import SearchField from "@/Components/Ui/SearchField.vue";
import SelectField from "@/Components/Ui/SelectField.vue";
import StatusPill from "@/Components/Ui/StatusPill.vue";
import { errorClass, hintClass, labelClass } from "@/Components/Ui/fieldClass";
import TryToolDialog from "./TryToolDialog.vue";
import { ask } from "./requests";

/**
 * The tools of one connection and what each may do. Choices stay on the page until they are
 * saved, and only the rows the owner touched are sent: the server takes every row it receives
 * as checked, so it would drop the "changed" mark of a tool nobody has looked at.
 *
 * Names, descriptions and fields come from the server: they are only ever printed as text.
 */
const props = defineProps({
    connection: { type: Object, required: true },
    // { max_enabled_tools, enabled_now }, for the whole account
    limits: { type: Object, required: true },
});

// changed: the stored connections or tools may differ from what the page shows
const emit = defineEmits(["close", "changed"]);

const { t } = useI18n();

// A longer list than this does not fit on one screen
const SEARCH_FROM = 12;
const LONG_DESCRIPTION = 160;

const linkClass =
    "text-sm font-medium text-indigo-600 hover:text-indigo-500 disabled:opacity-60 dark:text-indigo-400 dark:hover:text-indigo-300";

const levels = computed(() => ({
    off: { name: t("brain.tools.levels.off") },
    read: { name: t("brain.tools.levels.read"), text: t("brain.tools.levels.read_text") },
    write: { name: t("brain.tools.levels.write"), text: t("brain.tools.levels.write_text") },
    send: { name: t("brain.tools.levels.send"), text: t("brain.tools.levels.send_text") },
    destructive: { name: t("brain.tools.levels.destructive"), text: t("brain.tools.levels.destructive_text") },
}));

// The parts of a message a field can hold, besides its recipients
const contentFields = computed(() => ({
    subject: t("brain.tools.send.subject"),
    text: t("brain.tools.send.text"),
    html: t("brain.tools.send.html"),
    reply_to: t("brain.tools.send.reply_to"),
}));

// --- The list -------------------------------------------------------------------------
const tools = ref([]);
const loading = ref(true);
const loadFailure = ref("");
const saving = ref(false);
const saved = ref(false);
const saveFailure = ref("");
const bulkNote = ref("");
// Tool id => { field, message } of the last save
const errors = ref({});
// Tool id => { level, profile, keep, hash }: what the owner chose and has not saved
const drafts = reactive({});
// Tool id => true: the whole description, or what has changed, is shown
const described = reactive({});
const compared = reactive({});
const query = ref("");
const root = ref(null);

const isLong = (tool) => (tool.description?.length ?? 0) > LONG_DESCRIPTION;

const path = `/brain/tools/connections/${props.connection.id}/tools`;

let loads = 0;

const load = async () => {
    const mine = ++loads;
    loading.value = true;
    loadFailure.value = "";
    saveFailure.value = "";

    const { answer, failure } = await ask(window.axios.get(path), t);

    if (mine !== loads) return;

    loading.value = false;

    if (failure) {
        loadFailure.value = failure.message;
        emit("changed");
        return;
    }

    tools.value = answer.tools;
    errors.value = {};

    // A choice stands only for the definition it was made for
    const hashes = new Map(tools.value.map((tool) => [String(tool.id), tool.definition_hash]));
    for (const [id, draft] of Object.entries(drafts)) {
        if (hashes.get(id) !== draft.hash) delete drafts[id];
    }
};

onMounted(load);

// What needs a look comes first, what the server no longer offers comes last
const ordered = computed(() =>
    [...tools.value].sort((a, b) => b.changed - a.changed || a.missing - b.missing),
);

const shown = computed(() => {
    const words = query.value.trim().toLowerCase();
    if (!words) return ordered.value;

    return ordered.value.filter(
        (tool) =>
            errors.value[tool.id] ||
            [tool.name, tool.title, tool.description].some((text) => text?.toLowerCase().includes(words)),
    );
});

// --- Choices --------------------------------------------------------------------------
const emptyProfile = {
    recipients: [],
    subject: null,
    text: null,
    html: null,
    reply_to: null,
    no_email_recipient: false,
};

const fits = (profile, tool) =>
    [...profile.recipients, profile.subject, profile.text, profile.html, profile.reply_to].every(
        (field) => field === null || tool.properties.includes(field),
    );

const levelOf = (tool) => drafts[tool.id]?.level ?? tool.level;

const profileOf = (tool) => {
    if (drafts[tool.id]) return drafts[tool.id].profile;
    if (tool.send_profile && fits(tool.send_profile, tool)) return tool.send_profile;

    return tool.suggested_send_profile ?? emptyProfile;
};

const fingerprint = (profile) =>
    profile &&
    JSON.stringify([
        [...profile.recipients].sort(),
        profile.subject,
        profile.text,
        profile.html,
        profile.reply_to,
        profile.no_email_recipient,
    ]);

const choose = (tool, choice) => {
    const draft = { level: levelOf(tool), profile: profileOf(tool), keep: false, hash: tool.definition_hash, ...choice };
    const asStored =
        draft.level === tool.level &&
        (draft.level !== "send" || fingerprint(draft.profile) === fingerprint(tool.send_profile));

    if (asStored && !draft.keep) delete drafts[tool.id];
    else drafts[tool.id] = draft;

    delete errors.value[tool.id];
    saveFailure.value = "";
    saved.value = false;
    bulkNote.value = "";
};

// Back to what is stored, but sent with the save: that is what clears the "changed" mark
const keepAsIs = (tool) => {
    const keep = !drafts[tool.id]?.keep;
    delete drafts[tool.id];
    choose(tool, { keep });
};

const chooseProfile = (tool, part) => choose(tool, { profile: { ...profileOf(tool), ...part } });

const toggleRecipient = (tool, field) => {
    const { recipients } = profileOf(tool);

    chooseProfile(tool, {
        recipients: recipients.includes(field) ? recipients.filter((name) => name !== field) : [...recipients, field],
    });
};

const toggleNoEmail = (tool, checked) =>
    chooseProfile(tool, {
        no_email_recipient: checked,
        recipients: checked ? [] : (tool.suggested_send_profile?.recipients ?? []),
    });

const touched = computed(() => tools.value.filter((tool) => drafts[tool.id]));
const unsaved = computed(() => touched.value.length);

// --- The limit of the account ---------------------------------------------------------
// The other connections as they are, this one as it would be after a save
const enabled = computed(() => {
    const elsewhere = props.limits.enabled_now - props.connection.counts.enabled;

    return elsewhere + tools.value.filter((tool) => levelOf(tool) !== "off").length;
});

const overLimit = computed(() => enabled.value > props.limits.max_enabled_tools);

// Only what the list shows: a search must not switch on tools the owner cannot see
const readable = computed(() =>
    shown.value.filter(
        (tool) => levelOf(tool) === "off" && tool.suggested_level === "read" && !tool.changed && !tool.missing,
    ),
);

const enableReadable = () => {
    const wanted = readable.value;
    const room = Math.max(0, props.limits.max_enabled_tools - enabled.value);

    wanted.slice(0, room).forEach((tool) => choose(tool, { level: "read" }));

    bulkNote.value =
        wanted.length > room
            ? t("brain.tools.review.bulk_limit", {
                  on: room,
                  max: props.limits.max_enabled_tools,
                  left: wanted.length - room,
              })
            : t("brain.tools.review.bulk_done", { on: wanted.length });
};

// --- Saving ---------------------------------------------------------------------------
const save = async () => {
    if (saving.value || unsaved.value === 0) return;

    saving.value = true;
    saveFailure.value = "";
    bulkNote.value = "";
    errors.value = {};

    const sent = touched.value.map((tool) => ({
        id: tool.id,
        level: levelOf(tool),
        definition_hash: tool.definition_hash,
        ...(levelOf(tool) === "send" ? { send_profile: profileOf(tool) } : {}),
    }));

    const { failure } = await ask(window.axios.put(path, { tools: sent }), t);

    if (failure) {
        saving.value = false;
        saveFailure.value = failure.message || failure.fields.tools || "";

        for (const [key, message] of Object.entries(failure.fields)) {
            const [, index, field] = key.match(/^tools\.(\d+)\.(\w+)/) ?? [];
            if (index !== undefined) errors.value[sent[index].id] = { field, message };
        }
        if (Object.keys(errors.value).length > 0) saveFailure.value ||= t("brain.tools.review.not_saved");

        emit("changed");
        await nextTick();
        root.value?.querySelector("[aria-invalid=true]")?.focus();
        return;
    }

    Object.keys(drafts).forEach((id) => delete drafts[id]);
    emit("changed");
    await load();
    saving.value = false;
    saved.value = true;
};

// --- What a changed tool looked like --------------------------------------------------
const difference = (tool) => {
    const before = tool.previous?.properties ?? [];
    const added = tool.properties.filter((field) => !before.includes(field));
    const removed = before.filter((field) => !tool.properties.includes(field));
    // Said by the server, which compares the whole definitions: the page holds only a part of them
    const { description_changed: described = false, details_changed: details = false } = tool.previous ?? {};

    return {
        described,
        further: described && (tool.previous.description ?? "") === (tool.description ?? ""),
        added,
        removed,
        // The tool is marked as changed, so a comparison with nothing in it would not be true either
        details: details || !(described || added.length || removed.length),
    };
};

// --- Trying a tool --------------------------------------------------------------------
const trying = ref(false);
const tried = ref(null);

// The server runs only what is stored as reading, so an unsaved choice cannot be tried yet
const canTry = (tool) =>
    props.connection.status === "connected" && tool.level === "read" && levelOf(tool) === "read" && !tool.missing;

const tryTool = (tool) => {
    tried.value = tool;
    trying.value = true;
};

defineExpose({ unsaved, load, trying });
</script>

<template>
    <div ref="root">
        <Panel flush>
            <template #title>
                <span class="min-w-0 wrap-anywhere">{{ t("brain.tools.review.title", { name: connection.name }) }}</span>
            </template>
            <template #actions>
                <button type="button" :class="linkClass" @click="$emit('close')">{{ t("common.close") }}</button>
            </template>

            <div class="space-y-4 px-5 pb-5">
                <p class="text-sm text-slate-600 dark:text-slate-400">{{ t("brain.tools.review.intro") }}</p>

                <dl class="grid grid-cols-1 gap-x-8 gap-y-2 text-sm sm:grid-cols-2">
                    <div v-for="level in ['read', 'write', 'send', 'destructive']" :key="level">
                        <dt class="font-medium text-slate-900 dark:text-white">{{ levels[level].name }}</dt>
                        <dd class="text-slate-600 dark:text-slate-400">{{ levels[level].text }}</dd>
                    </div>
                </dl>

                <p class="text-sm text-slate-600 dark:text-slate-400">{{ t("brain.tools.levels.asking") }}</p>
                <p class="text-sm text-slate-900 dark:text-white">{{ t("brain.tools.levels.phone_unchecked") }}</p>
            </div>

            <div v-if="loadFailure" class="flex flex-wrap items-center gap-3 border-t border-slate-200 px-5 py-6 dark:border-slate-700/60">
                <p role="alert" class="text-sm text-slate-900 dark:text-white">{{ loadFailure }}</p>
                <SecondaryButton @click="load">{{ t("brain.tools.review.reload") }}</SecondaryButton>
            </div>

            <p
                v-else-if="loading && tools.length === 0"
                role="status"
                class="border-t border-slate-200 px-5 py-6 text-sm text-slate-600 dark:border-slate-700/60 dark:text-slate-400"
            >
                {{ t("common.loading") }}
            </p>

            <p
                v-else-if="tools.length === 0"
                class="border-t border-slate-200 px-5 py-6 text-sm text-slate-600 dark:border-slate-700/60 dark:text-slate-400"
            >
                {{ t("brain.tools.review.empty") }}
            </p>

            <fieldset v-else :disabled="saving || loading" class="min-w-0">
                <legend class="sr-only">{{ t("brain.tools.review.title", { name: connection.name }) }}</legend>

                <div class="flex flex-wrap items-center gap-3 border-t border-slate-200 px-5 py-4 dark:border-slate-700/60">
                    <SearchField
                        v-if="tools.length > SEARCH_FROM"
                        v-model="query"
                        :placeholder="t('brain.tools.review.search')"
                    />
                    <SecondaryButton :disabled="readable.length === 0" @click="enableReadable">
                        {{ t("brain.tools.review.bulk") }}
                    </SecondaryButton>
                    <p role="status" class="text-sm text-slate-600 dark:text-slate-400" :class="{ 'sr-only': !bulkNote }">
                        {{ bulkNote }}
                    </p>
                </div>

                <p
                    v-if="shown.length === 0"
                    class="border-t border-slate-200 px-5 py-6 text-sm text-slate-600 dark:border-slate-700/60 dark:text-slate-400"
                >
                    {{ t("brain.tools.review.not_found") }}
                </p>

                <ul class="divide-y divide-slate-200 border-t border-slate-200 dark:divide-slate-700/60 dark:border-slate-700/60">
                    <li v-for="tool in shown" :key="tool.id" class="flex flex-col gap-3 px-5 py-4">
                        <div class="grid grid-cols-1 gap-x-6 gap-y-3 md:grid-cols-[minmax(0,1fr)_14rem]">
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <p
                                        :id="`tool-name-${tool.id}`"
                                        class="min-w-0 break-all font-mono text-sm font-semibold"
                                        :class="tool.missing ? 'text-slate-500 dark:text-slate-400' : 'text-slate-900 dark:text-white'"
                                    >
                                        {{ tool.name }}
                                    </p>
                                    <StatusPill v-if="tool.changed" tone="warning">{{ t("brain.tools.review.changed") }}</StatusPill>
                                    <StatusPill v-if="tool.missing" tone="neutral">{{ t("brain.tools.review.missing") }}</StatusPill>
                                    <StatusPill v-if="drafts[tool.id]" tone="info">{{ t("brain.tools.review.unsaved") }}</StatusPill>
                                </div>
                                <p v-if="tool.title && tool.title !== tool.name" class="mt-0.5 break-words text-sm text-slate-800 dark:text-slate-200">
                                    {{ tool.title }}
                                </p>
                                <p
                                    v-if="tool.description"
                                    class="mt-1 break-words text-sm text-slate-600 dark:text-slate-400"
                                    :class="{ 'line-clamp-2': isLong(tool) && !described[tool.id] }"
                                >
                                    {{ tool.description }}
                                </p>
                                <p v-else class="mt-1 text-sm text-slate-600 dark:text-slate-400">
                                    {{ t("brain.tools.review.no_description") }}
                                </p>
                                <p v-if="tool.description_cut" class="mt-1 text-sm font-medium text-slate-800 dark:text-slate-200">
                                    {{ t("brain.tools.review.description_cut") }}
                                </p>
                                <button
                                    v-if="isLong(tool)"
                                    type="button"
                                    :aria-expanded="!!described[tool.id]"
                                    :class="linkClass"
                                    @click="described[tool.id] = !described[tool.id]"
                                >
                                    <template v-if="described[tool.id]">{{ t("brain.tools.review.less") }}</template>
                                    <template v-else-if="tool.description_cut">{{ t("brain.tools.review.more_part") }}</template>
                                    <template v-else>{{ t("brain.tools.review.more") }}</template>
                                </button>
                                <p v-if="tool.missing" class="mt-1 text-sm text-slate-600 dark:text-slate-400">
                                    {{ t("brain.tools.review.missing_text") }}
                                    <template v-if="levelOf(tool) !== 'off'">{{ t("brain.tools.review.missing_counts") }}</template>
                                </p>
                            </div>

                            <div class="min-w-0">
                                <span :id="`tool-level-label-${tool.id}`" class="sr-only">{{ t("brain.tools.review.level") }}</span>
                                <SelectField
                                    :model-value="levelOf(tool)"
                                    :label="t('brain.tools.review.level')"
                                    :aria-labelledby="`tool-level-label-${tool.id} tool-name-${tool.id}`"
                                    :aria-describedby="`tool-hint-${tool.id} tool-error-${tool.id}`"
                                    :aria-invalid="!!errors[tool.id]"
                                    class="w-full"
                                    :class="{ '!border-rose-500': errors[tool.id] }"
                                    @update:model-value="choose(tool, { level: $event })"
                                >
                                    <template v-for="(level, value) in levels" :key="value">
                                        <!-- A tool that is gone can only be switched off -->
                                        <option v-if="!tool.missing || value === 'off' || value === tool.level" :value="value">
                                            {{ level.name }}
                                        </option>
                                    </template>
                                </SelectField>
                                <p :id="`tool-hint-${tool.id}`" :class="hintClass">
                                    <template v-if="tool.suggested_level && !tool.missing">
                                        {{ t("brain.tools.review.hint", { level: levels[tool.suggested_level].name }) }}
                                    </template>
                                </p>
                                <button v-if="canTry(tool)" type="button" class="mt-1" :class="linkClass" @click="tryTool(tool)">
                                    {{ t("brain.tools.review.try") }}
                                </button>
                            </div>
                        </div>

                        <div :id="`tool-error-${tool.id}`" class="empty:hidden">
                            <template v-if="errors[tool.id]">
                                <p :class="errorClass">{{ errors[tool.id].message }}</p>
                                <button
                                    v-if="errors[tool.id].field === 'definition_hash'"
                                    type="button"
                                    class="mt-1"
                                    :class="linkClass"
                                    @click="load"
                                >
                                    {{ t("brain.tools.review.reload") }}
                                </button>
                            </template>
                        </div>

                        <!-- The server changed the tool after the owner had checked it -->
                        <div v-if="tool.changed" class="space-y-3">
                            <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                                <button
                                    type="button"
                                    :aria-expanded="!!compared[tool.id]"
                                    :class="linkClass"
                                    @click="compared[tool.id] = !compared[tool.id]"
                                >
                                    {{ compared[tool.id] ? t("brain.tools.review.hide_change") : t("brain.tools.review.show_change") }}
                                </button>
                                <SecondaryButton v-if="levelOf(tool) !== 'off'" @click="choose(tool, { level: 'off' })">
                                    {{ t("brain.tools.review.switch_off") }}
                                </SecondaryButton>
                                <SecondaryButton
                                    :aria-pressed="!!drafts[tool.id]?.keep"
                                    :class="{ '!border-indigo-500 !text-indigo-700 dark:!text-indigo-300': drafts[tool.id]?.keep }"
                                    @click="keepAsIs(tool)"
                                >
                                    {{ t("brain.tools.review.keep") }}
                                </SecondaryButton>
                            </div>

                            <dl
                                v-if="compared[tool.id]"
                                class="grid grid-cols-1 gap-4 rounded-xl border border-slate-200 p-4 text-sm sm:grid-cols-2 dark:border-slate-700/60"
                            >
                                <div v-if="difference(tool).further" class="min-w-0 sm:col-span-2">
                                    <dt :class="labelClass">{{ t("brain.tools.review.description_further") }}</dt>
                                    <dd class="mt-1 text-slate-600 dark:text-slate-400">
                                        {{ t("brain.tools.review.description_further_text") }}
                                    </dd>
                                </div>
                                <template v-else-if="difference(tool).described">
                                    <div class="min-w-0">
                                        <dt :class="labelClass">{{ t("brain.tools.review.description_before") }}</dt>
                                        <dd class="mt-1 break-words text-slate-600 dark:text-slate-400">
                                            {{ tool.previous.description || t("brain.tools.review.no_description") }}
                                            <p v-if="tool.previous.description_cut" class="mt-1 text-sm font-medium text-slate-800 dark:text-slate-200">
                                                {{ t("brain.tools.review.description_cut") }}
                                            </p>
                                        </dd>
                                    </div>
                                    <div class="min-w-0">
                                        <dt :class="labelClass">{{ t("brain.tools.review.description_now") }}</dt>
                                        <dd class="mt-1 break-words text-slate-600 dark:text-slate-400">
                                            {{ tool.description || t("brain.tools.review.no_description") }}
                                            <p v-if="tool.description_cut" class="mt-1 text-sm font-medium text-slate-800 dark:text-slate-200">
                                                {{ t("brain.tools.review.description_cut") }}
                                            </p>
                                        </dd>
                                    </div>
                                </template>
                                <div v-if="difference(tool).added.length" class="min-w-0">
                                    <dt :class="labelClass">{{ t("brain.tools.review.fields_added") }}</dt>
                                    <dd class="mt-1 break-all font-mono text-xs text-slate-600 dark:text-slate-400">
                                        {{ difference(tool).added.join(", ") }}
                                    </dd>
                                </div>
                                <div v-if="difference(tool).removed.length" class="min-w-0">
                                    <dt :class="labelClass">{{ t("brain.tools.review.fields_removed") }}</dt>
                                    <dd class="mt-1 break-all font-mono text-xs text-slate-600 dark:text-slate-400">
                                        {{ difference(tool).removed.join(", ") }}
                                    </dd>
                                </div>
                                <div v-if="difference(tool).details" class="min-w-0 sm:col-span-2">
                                    <dt :class="labelClass">{{ t("brain.tools.review.details_changed") }}</dt>
                                    <dd class="mt-1 text-slate-600 dark:text-slate-400">
                                        {{ t("brain.tools.review.details_changed_text") }}
                                    </dd>
                                </div>
                            </dl>
                        </div>

                        <!-- A tool that sends: where the recipient and the message go -->
                        <div
                            v-if="levelOf(tool) === 'send' && !tool.missing"
                            class="space-y-4 rounded-xl border border-slate-200 p-4 dark:border-slate-700/60"
                        >
                            <p class="text-sm text-slate-600 dark:text-slate-400">{{ t("brain.tools.send.intro") }}</p>

                            <fieldset v-if="tool.properties.length" :disabled="profileOf(tool).no_email_recipient" class="min-w-0">
                                <legend :class="labelClass">{{ t("brain.tools.send.recipients") }}</legend>
                                <div class="mt-1 flex flex-wrap gap-x-5 gap-y-1">
                                    <label v-for="field in tool.properties" :key="field" class="flex min-h-8 min-w-0 items-center gap-2">
                                        <input
                                            type="checkbox"
                                            :checked="profileOf(tool).recipients.includes(field)"
                                            class="h-4 w-4 shrink-0 accent-indigo-600"
                                            @change="toggleRecipient(tool, field)"
                                        />
                                        <span
                                            class="min-w-0 break-all font-mono text-xs"
                                            :class="
                                                profileOf(tool).no_email_recipient
                                                    ? 'text-slate-500 dark:text-slate-400'
                                                    : 'text-slate-800 dark:text-slate-200'
                                            "
                                        >{{ field }}</span>
                                    </label>
                                </div>
                            </fieldset>

                            <label class="flex min-h-8 items-start gap-2 text-sm text-slate-800 dark:text-slate-200">
                                <input
                                    type="checkbox"
                                    :checked="profileOf(tool).no_email_recipient"
                                    class="mt-0.5 h-4 w-4 shrink-0 accent-indigo-600"
                                    @change="toggleNoEmail(tool, $event.target.checked)"
                                />
                                <span>
                                    {{ t("brain.tools.send.no_email") }}
                                    <span class="block text-xs text-slate-600 dark:text-slate-400">{{ t("brain.tools.send.no_email_hint") }}</span>
                                </span>
                            </label>

                            <div v-if="tool.properties.length" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <div v-for="(label, part) in contentFields" :key="part" class="min-w-0">
                                    <span aria-hidden="true" :class="labelClass">{{ label }}</span>
                                    <SelectField
                                        :model-value="profileOf(tool)[part] ?? ''"
                                        :label="label"
                                        class="mt-1 w-full"
                                        @update:model-value="chooseProfile(tool, { [part]: $event || null })"
                                    >
                                        <option value="">{{ t("brain.tools.send.no_field") }}</option>
                                        <option v-for="field in tool.properties" :key="field" :value="field">{{ field }}</option>
                                    </SelectField>
                                </div>
                            </div>
                        </div>
                    </li>
                </ul>
            </fieldset>

            <!-- Always in view: how much is switched on, what is not saved, and the way to save it -->
            <div
                v-if="tools.length > 0 && !loadFailure"
                class="sticky bottom-0 z-10 flex flex-wrap items-center gap-x-4 gap-y-2 rounded-b-2xl border-t border-slate-200 bg-white px-5 py-2.5 sm:py-4 dark:border-slate-700/60 dark:bg-slate-800"
            >
                <p v-if="saveFailure" role="alert" class="basis-full text-sm text-rose-700 dark:text-rose-300">{{ saveFailure }}</p>
                <p v-else-if="overLimit" role="alert" class="basis-full text-sm text-rose-700 dark:text-rose-300">
                    {{ t("brain.tools.review.over_limit", { count: enabled - limits.max_enabled_tools }) }}
                </p>
                <div class="min-w-0 flex-1 text-sm max-sm:text-xs">
                    <p class="font-medium tabular-nums text-slate-900 dark:text-white">
                        {{ t("brain.tools.enabled_account", { count: enabled, max: limits.max_enabled_tools }) }}
                    </p>
                    <p role="status" class="tabular-nums text-slate-600 dark:text-slate-400">
                        <template v-if="unsaved">
                            {{ t("brain.tools.review.unsaved_count", { count: unsaved }) }}
                        </template>
                        <template v-else-if="saved">{{ t("brain.tools.review.saved") }}</template>
                        <template v-else>{{ t("brain.tools.review.save_note") }}</template>
                    </p>
                </div>
                <PrimaryButton type="button" class="shrink-0" :disabled="saving || loading || unsaved === 0" @click="save">
                    {{ saving ? t("common.saving") : t("common.save") }}
                </PrimaryButton>
            </div>
        </Panel>

        <TryToolDialog
            :show="trying"
            :connection-id="connection.id"
            :tool="tried"
            @close="trying = false"
            @ran="$emit('changed')"
        />
    </div>
</template>
