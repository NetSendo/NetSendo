<script setup>
import { ref, watch } from "vue";
import { useI18n } from "vue-i18n";
import CodeBlock from "@/Components/Ui/CodeBlock.vue";
import FormDialog from "@/Components/Ui/FormDialog.vue";
import Notice from "@/Components/Ui/Notice.vue";
import { errorClass, fieldClass, hintClass, labelClass } from "@/Components/Ui/fieldClass";
import { ask } from "./requests";

/**
 * Runs one reading tool by hand and shows what the server answered, as plain text.
 */
const props = defineProps({
    show: { type: Boolean, required: true },
    connectionId: { type: Number, required: true },
    // A row of the tool list; stays set while the dialog closes
    tool: { type: Object, default: null },
});

// ran: a call has ended, whatever the result; the connection's state may have changed with it
const emit = defineEmits(["close", "ran"]);

const { t } = useI18n();

const text = ref("");
const invalid = ref(false);
const failure = ref("");
const result = ref(null);
const processing = ref(false);

let attempt = 0;

watch(
    () => props.show,
    (show) => {
        attempt++;
        processing.value = false;
        invalid.value = false;
        failure.value = "";
        result.value = null;
        text.value = show
            ? JSON.stringify(Object.fromEntries(props.tool.required.map((name) => [name, ""])), null, 2)
            : "";
    },
);

const isObject = (json) => {
    try {
        const value = JSON.parse(json);

        return typeof value === "object" && value !== null && !Array.isArray(value);
    } catch {
        return false;
    }
};

const run = async () => {
    if (processing.value) return;

    const json = text.value.trim() || "{}";
    failure.value = "";
    result.value = null;
    invalid.value = !isObject(json);
    if (invalid.value) return;

    const mine = ++attempt;
    processing.value = true;

    // Sent as typed: read and written again by the browser, a long number would lose its last digits
    const { answer, failure: refused } = await ask(
        window.axios.post(
            `/brain/tools/connections/${props.connectionId}/tools/${props.tool.id}/try`,
            `{"arguments":${json}}`,
            { headers: { "Content-Type": "application/json" } },
        ),
        t,
    );

    if (mine === attempt) {
        processing.value = false;
        result.value = answer;
        failure.value = refused?.message ?? "";
    }

    emit("ran");
};
</script>

<template>
    <FormDialog
        :show="show"
        max-width="2xl"
        :title="t('brain.tools.try.title')"
        :processing="processing"
        :submit-label="t('brain.tools.try.run')"
        :processing-label="t('brain.tools.try.running')"
        :toast="failure ? { message: failure, success: false } : null"
        @close="$emit('close')"
        @submit="run"
    >
        <div v-if="tool" class="space-y-5">
            <div>
                <p class="break-all font-mono text-sm font-semibold text-slate-900 dark:text-white">{{ tool.name }}</p>
                <p class="mt-1 text-sm text-slate-600 dark:text-slate-400">{{ t("brain.tools.try.intro") }}</p>
            </div>

            <div>
                <label for="tool-arguments" :class="labelClass">{{ t("brain.tools.try.arguments") }}</label>
                <textarea
                    id="tool-arguments"
                    v-model="text"
                    rows="6"
                    autocomplete="off"
                    autocapitalize="off"
                    spellcheck="false"
                    :aria-invalid="invalid"
                    aria-describedby="tool-arguments-help"
                    class="mt-1 font-mono"
                    :class="[fieldClass, { '!border-rose-500': invalid }]"
                ></textarea>
                <div id="tool-arguments-help">
                    <p v-if="invalid" role="alert" :class="errorClass">{{ t("brain.tools.try.invalid") }}</p>
                    <p :class="hintClass">{{ t("brain.tools.try.arguments_hint") }}</p>
                    <p v-if="tool.properties.length" class="break-words" :class="hintClass">
                        {{ t("brain.tools.try.fields") }}
                        <span class="break-all font-mono">{{ tool.properties.join(", ") }}</span>
                    </p>
                </div>
            </div>

            <div v-if="result" class="space-y-3">
                <p role="status" :class="labelClass">{{ t("brain.tools.try.result") }}</p>
                <Notice v-if="result.is_error" tone="warning">{{ t("brain.tools.try.tool_error") }}</Notice>
                <CodeBlock v-if="result.text" :code="result.text" />
                <p v-else class="text-sm text-slate-600 dark:text-slate-400">{{ t("brain.tools.try.empty") }}</p>
                <p v-if="result.truncated" class="text-sm text-slate-600 dark:text-slate-400">
                    {{ t("brain.tools.try.truncated") }}
                </p>
            </div>
        </div>
    </FormDialog>
</template>
