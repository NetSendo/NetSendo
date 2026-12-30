<script setup>
import { onBeforeUnmount, onMounted, ref } from "vue";
import { useI18n } from "vue-i18n";

/** One photo over the whole page. Shown for as long as it is mounted. */
defineProps({
    // As BrainAttachment::forPanel() gives it
    file: { type: Object, required: true },
});

const emit = defineEmits(["close"]);

const { t } = useI18n();
const dialog = ref(null);
const closeButton = ref(null);
let overflowBefore = "";

// The native way does not work here: the dialogs of the page cancel this key for all of it
const onKeydown = (event) => {
    if (event.key === "Escape") emit("close");
};

onMounted(() => {
    overflowBefore = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    document.addEventListener("keydown", onKeydown);
    dialog.value.showModal();
    closeButton.value.focus();
});

onBeforeUnmount(() => {
    document.removeEventListener("keydown", onKeydown);
    document.body.style.overflow = overflowBefore;
    dialog.value?.close();
});
</script>

<template>
    <!-- Out of the chat column, whose size containment would hold it inside -->
    <Teleport to="body">
        <dialog
            ref="dialog"
            role="dialog"
            aria-modal="true"
            :aria-label="t('brain.attachments.image_alt', { name: file.name })"
            class="fixed inset-0 m-0 flex h-full max-h-none w-full max-w-none items-center justify-center bg-slate-950/80 p-4 backdrop:bg-transparent sm:p-10"
            @click.self="$emit('close')"
            @cancel.prevent="$emit('close')"
        >
            <img
                :src="file.url"
                :alt="t('brain.attachments.image_alt', { name: file.name })"
                :width="file.width"
                :height="file.height"
                draggable="false"
                class="h-auto max-h-full w-auto max-w-full rounded-lg object-contain shadow-2xl"
            />
            <button
                ref="closeButton"
                type="button"
                class="absolute right-4 top-4 flex h-11 w-11 items-center justify-center rounded-full bg-slate-900/80 text-white transition-colors hover:bg-slate-700 focus-visible:outline-2 focus-visible:outline-white"
                :title="t('brain.attachments.close')"
                :aria-label="t('brain.attachments.close')"
                @click="$emit('close')"
            >
                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        </dialog>
    </Teleport>
</template>
