<script setup>
import { ref, watch } from "vue";
import { useI18n } from "vue-i18n";

/** The files of the message being written, above the text field. */
const props = defineProps({
    // Of useAttachments()
    items: { type: Array, required: true },
});

defineEmits(["remove"]);

const { t } = useI18n();

const list = ref(null);

/** Scrolls the row, and only the row, until the chip is in view. */
const reveal = (key) => {
    const row = list.value;
    const chip = row?.querySelector(`[data-key="${key}"]`);
    if (!chip) return;

    const bottom = chip.offsetTop + chip.offsetHeight;
    if (bottom > row.scrollTop + row.clientHeight) row.scrollTop = bottom - row.clientHeight;
    if (chip.offsetTop < row.scrollTop) row.scrollTop = chip.offsetTop;
};

// A chip that was added or refused below the fold would look as if nothing had happened
watch(
    () => props.items.map(({ key, status }) => ({ key, refused: status === "error" })),
    (now, before) => {
        const known = new Map(before.map(({ key, refused }) => [key, refused]));
        const changed = now.filter(({ key, refused }) => !known.has(key) || (refused && !known.get(key)));
        const shown = changed.findLast(({ refused }) => refused) ?? changed.at(-1);
        if (shown) reveal(shown.key);
    },
    { flush: "post" },
);
</script>

<template>
    <!-- "relative": the place of a chip is measured from the row -->
    <ul
        v-if="items.length"
        ref="list"
        class="relative mb-3 grid max-h-40 grid-cols-1 gap-2 overflow-y-auto sm:grid-cols-[repeat(auto-fill,minmax(10rem,1fr))]"
    >
        <li
            v-for="item in items"
            :key="item.key"
            :data-key="item.key"
            class="flex min-w-0 items-center gap-2 rounded-xl border p-1.5 pr-1 text-xs"
            :class="
                item.status === 'error'
                    ? 'col-span-full border-rose-300 bg-rose-50 dark:border-rose-500/40 dark:bg-rose-500/10'
                    : 'border-slate-200 bg-slate-50 dark:border-slate-600 dark:bg-slate-700/50'
            "
        >
            <img
                v-if="item.thumbUrl"
                :src="item.thumbUrl"
                :alt="t('brain.attachments.image_alt', { name: item.name })"
                draggable="false"
                class="h-10 w-10 flex-shrink-0 rounded-lg object-cover"
            />
            <span
                v-else
                aria-hidden="true"
                class="flex h-10 w-10 flex-shrink-0 items-center justify-center rounded-lg text-[10px] font-bold"
                :class="
                    item.status === 'error'
                        ? 'bg-rose-100 text-rose-600 dark:bg-rose-500/20 dark:text-rose-300'
                        : 'bg-slate-200 text-slate-600 dark:bg-slate-600 dark:text-slate-200'
                "
            >
                <template v-if="item.status === 'error'">!</template>
                <template v-else-if="item.kind === 'pdf'">PDF</template>
                <svg v-else class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        stroke-width="1.5"
                        d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"
                    />
                </svg>
            </span>

            <div class="min-w-0 flex-1">
                <p class="truncate font-medium text-slate-700 dark:text-slate-200" :title="item.name">{{ item.name }}</p>
                <p v-if="item.status === 'error'" role="alert" class="text-rose-600 dark:text-rose-300">{{ item.error }}</p>
                <template v-else-if="item.status === 'uploading'">
                    <p class="text-slate-500 dark:text-slate-400">{{ t("brain.attachments.uploading") }}</p>
                    <div
                        role="progressbar"
                        :aria-label="item.name"
                        :aria-valuenow="item.progress"
                        aria-valuemin="0"
                        aria-valuemax="100"
                        class="mt-1 h-1 overflow-hidden rounded-full bg-slate-200 dark:bg-slate-600"
                    >
                        <!-- All sent: the server is still reading the file -->
                        <div
                            class="h-full rounded-full bg-cyan-500 transition-[width]"
                            :class="{ 'animate-pulse': item.progress === 100 }"
                            :style="{ width: `${item.progress}%` }"
                        ></div>
                    </div>
                </template>
                <p v-else-if="item.pages" class="text-slate-500 dark:text-slate-400">
                    {{ t("brain.attachments.pages", { count: item.pages }, item.pages) }}
                </p>
            </div>

            <button
                type="button"
                class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-lg text-slate-400 transition-colors hover:bg-slate-200 hover:text-slate-700 dark:hover:bg-slate-600 dark:hover:text-white"
                :title="t('brain.attachments.remove', { name: item.name })"
                :aria-label="t('brain.attachments.remove', { name: item.name })"
                @click="$emit('remove', item.key)"
            >
                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        </li>
    </ul>
</template>
