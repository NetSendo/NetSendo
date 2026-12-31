<script setup>
defineProps({
    length: { type: Number, required: true },
    max: { type: Number, required: true },
});
</script>

<template>
    <span
        class="text-xs font-medium tabular-nums transition-colors"
        :class="{
            'text-slate-400 dark:text-slate-500': length < max * 0.8,
            'text-amber-500 dark:text-amber-400': length >= max * 0.8 && length < max * 0.95,
            'text-red-500 dark:text-red-400': length >= max * 0.95,
        }"
    >
        {{ length.toLocaleString() }} / {{ max.toLocaleString() }}
    </span>
</template>
