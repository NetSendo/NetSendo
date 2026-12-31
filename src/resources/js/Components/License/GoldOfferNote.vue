<script setup>
/**
 * GOLD for 0 USD in the store's "First Thousand" programme, said in two sentences with a
 * link to the rules. Goes wherever the panel names the GOLD price; shows only while the
 * shared `license.offer` is set (App\Services\FirstThousandProgramme: the programme is open
 * and this installation has no GOLD), so a page can place it without a condition of its own.
 *
 *   <GoldOfferNote headline />   with "GOLD for 0 USD in the … programme" on top
 *   <GoldOfferNote plain />      text only, for a spot that already has a frame
 *   <GoldOfferNote>…</GoldOfferNote>   the slot is what shows when there is no offer
 *                                      (the regular price)
 */
import { computed } from 'vue';
import { useLicense } from '@/Composables/useLicense';
import { useDateTime } from '@/Composables/useDateTime';

// class and other attributes belong to the note, not to what the slot shows
defineOptions({ inheritAttrs: false });

defineProps({
    headline: {
        type: Boolean,
        default: false,
    },
    plain: {
        type: Boolean,
        default: false,
    },
});

const { offer } = useLicense();
const { locale } = useDateTime();

// The last day the programme takes new installations, a calendar day in UTC
const closesOn = computed(() => {
    const day = offer.value?.closes_on;
    if (!day) return null;

    const date = new Date(`${day}T00:00:00Z`);
    if (Number.isNaN(date.getTime())) return null;

    return new Intl.DateTimeFormat(locale.value, { dateStyle: 'long', timeZone: 'UTC' }).format(date);
});
</script>

<template>
    <div
        v-if="offer"
        v-bind="$attrs"
        class="text-left text-sm"
        :class="
            plain
                ? 'text-gray-700 dark:text-gray-300'
                : 'rounded-xl border border-amber-200 bg-amber-50 p-4 text-amber-950 dark:border-amber-700/50 dark:bg-amber-900/20 dark:text-amber-100'
        "
        data-testid="gold-offer-note"
    >
        <p v-if="headline" class="mb-1 font-semibold">
            {{ $t('license.first_thousand.headline', { price: offer.price }) }}
        </p>
        <p>
            {{ $t('license.first_thousand.on', { n: offer.trial_days }, offer.trial_days) }}
            {{ $t('license.first_thousand.keep', { n: offer.review_days }, offer.review_days) }}
        </p>
        <p class="mt-2 text-xs" :class="plain ? 'text-gray-500 dark:text-gray-400' : 'text-amber-900/80 dark:text-amber-100/80'">
            {{ $t('license.first_thousand.regular', { regular: offer.regular_price }) }}
            <template v-if="closesOn">{{ $t('license.first_thousand.closes_on', { date: closesOn }) }}{{ ' ' }}</template>
            <a
                :href="offer.rules_url"
                target="_blank"
                rel="noopener"
                class="whitespace-nowrap font-medium underline hover:no-underline"
            >{{ $t('license.first_thousand.rules') }}</a>
        </p>
    </div>
    <slot v-else />
</template>
