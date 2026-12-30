<script setup>
import { nextTick, ref } from "vue";
import { useI18n } from "vue-i18n";
import { formatFileSize } from "@/Composables/useImageCompression";
import ImageLightbox from "./ImageLightbox.vue";

/** The files of a sent message, inside the bubble of the user. */
defineProps({
    // As BrainAttachment::forPanel() gives them
    files: { type: Array, required: true },
});

const { t } = useI18n();
const shown = ref(null);
let opener = null;

const open = (file, event) => {
    opener = event.currentTarget;
    shown.value = file;
};

const close = async () => {
    shown.value = null;
    // The page takes no focus while the dialog is still there
    await nextTick();
    opener?.focus();
    opener = null;
};

const details = (file) =>
    [file.pages ? t("brain.attachments.pages", { count: file.pages }, file.pages) : "", formatFileSize(file.size)]
        .filter(Boolean)
        .join(" · ");
</script>

<template>
    <div>
        <ul class="flex flex-wrap gap-2">
            <li v-for="file in files" :key="file.id" class="min-w-0" :class="{ 'w-full': !file.available || file.kind === 'pdf' }">
                <div v-if="!file.available" class="rounded-lg border border-dashed border-white/50 px-3 py-2 text-xs text-white/80">
                    <p class="truncate" :title="file.name">{{ file.name }}</p>
                    <p>{{ t("brain.attachments.unavailable") }}</p>
                </div>

                <a
                    v-else-if="file.kind === 'pdf'"
                    :href="file.url"
                    target="_blank"
                    rel="noopener"
                    :title="t('brain.attachments.open_pdf')"
                    class="flex items-center gap-2 rounded-lg bg-white/15 p-2 text-xs transition-colors hover:bg-white/25 focus-visible:outline-2 focus-visible:outline-white"
                >
                    <span
                        aria-hidden="true"
                        class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-md bg-white text-[10px] font-bold text-rose-600"
                        >PDF</span
                    >
                    <span class="min-w-0 flex-1">
                        <span class="block truncate font-medium" :title="file.name">{{ file.name }}</span>
                        <span class="block text-white/80">{{ details(file) }}</span>
                    </span>
                </a>

                <button
                    v-else
                    type="button"
                    aria-haspopup="dialog"
                    class="block overflow-hidden rounded-lg transition-opacity hover:opacity-90 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white"
                    @click="open(file, $event)"
                >
                    <!-- The size is fixed, so that the chat does not jump when the picture arrives -->
                    <img
                        :src="file.thumb_url"
                        :alt="t('brain.attachments.image_alt', { name: file.name })"
                        draggable="false"
                        class="h-18 w-18 bg-white/15 object-cover sm:h-32 sm:w-32"
                    />
                </button>
            </li>
        </ul>

        <ImageLightbox v-if="shown" :file="shown" @close="close" />
    </div>
</template>
