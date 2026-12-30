<script setup>
import ToolServerPage from "@/Components/Marketplace/ToolServerPage.vue";
import { computed } from "vue";
import { useI18n } from "vue-i18n";

/** Marketplace → GAPLI: the dropshipping platform's tool server and the button that connects it. */
const { t, locale } = useI18n();

// GAPLI has Polish and English pages; every other language gets the English ones
const polish = computed(() => locale.value === "pl");
const siteUrl = computed(() => (polish.value ? "https://gapli.com" : "https://gapli.com/en"));

const features = computed(() =>
    [
        { key: "catalog", icon: "📦" },
        { key: "offers", icon: "🏷️" },
        { key: "orders", icon: "🧾" },
        { key: "store", icon: "🏪" },
    ].map(({ key, icon }) => ({
        icon,
        title: t(`marketplace.gapli.features.${key}.title`),
        description: t(`marketplace.gapli.features.${key}.description`),
    })),
);

const links = computed(() => [
    {
        label: t("marketplace.gapli.channels_link"),
        href: polish.value ? "https://gapli.com/integracje" : "https://gapli.com/en/integrations",
    },
    { label: t("marketplace.gapli.api_link"), href: "https://gapli.com/api-info" },
]);
</script>

<template>
    <ToolServerPage
        name="GAPLI"
        icon="🛒"
        tone="orange"
        service-key="gapli"
        :site-url="siteUrl"
        :subtitle="t('marketplace.gapli.hero_subtitle')"
        :description="t('marketplace.gapli.hero_description')"
        :features="features"
        :features-note="t('marketplace.gapli.features_note')"
        :account-step="t('marketplace.gapli.account_step')"
        :links="links"
    />
</template>
