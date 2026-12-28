<script setup>
/** What a tool may do, as a sign next to its name: an eye, a pencil, a paper plane, a warning. */
defineProps({
    // read | write | send | destructive; anything else (a tool that does not exist) gets a dot
    level: { type: String, required: true },
});

const PATHS = {
    read: "M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12zM12 14.75a2.75 2.75 0 100-5.5 2.75 2.75 0 000 5.5z",
    write: "M16.5 4.5l3 3L8 19l-4 1 1-4L16.5 4.5zM14 7l3 3",
    send: "M21 3L10.5 13.5M21 3l-6.5 18-4-7.5L3 9.5 21 3z",
    destructive: "M12 9v4m0 3.5h.01M10.4 4.2L2.6 17.6A1.85 1.85 0 004.2 20.4h15.6a1.85 1.85 0 001.6-2.8L13.6 4.2a1.85 1.85 0 00-3.2 0z",
};
</script>

<template>
    <svg
        aria-hidden="true"
        class="h-4 w-4 shrink-0"
        :class="level === 'destructive' ? 'text-rose-600 dark:text-rose-400' : 'text-slate-500 dark:text-slate-400'"
        fill="none"
        stroke="currentColor"
        stroke-width="1.8"
        stroke-linecap="round"
        stroke-linejoin="round"
        viewBox="0 0 24 24"
    >
        <path v-if="PATHS[level]" :d="PATHS[level]" />
        <circle v-else cx="12" cy="12" r="3" />
    </svg>
</template>
