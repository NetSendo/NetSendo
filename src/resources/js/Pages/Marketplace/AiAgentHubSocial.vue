<script setup>
import ToolServerPage from "@/Components/Marketplace/ToolServerPage.vue";
import { computed } from "vue";
import { useI18n } from "vue-i18n";

/** Marketplace → AI Agent HUB Social Media: the social media module's tool server and the button that connects it. */
const { t, locale } = useI18n();

// The service has Polish and English pages; every other language gets the English ones
const polish = computed(() => locale.value === "pl");
const siteUrl = computed(() => (polish.value ? "https://sms.aiagenthub.pl" : "https://sms.aiagenthub.pl/en"));

const features = computed(() =>
    [
        { key: "publishing", icon: "📱" },
        { key: "calendar", icon: "🗓️" },
        { key: "comments", icon: "💬" },
        { key: "stats", icon: "📈" },
    ].map(({ key, icon }) => ({
        icon,
        title: t(`marketplace.social_hub.features.${key}.title`),
        description: t(`marketplace.social_hub.features.${key}.description`),
    })),
);

const links = computed(() => [
    {
        label: t("marketplace.social_hub.tools_link"),
        href: polish.value ? "https://sms.aiagenthub.pl/narzedzia-mcp" : "https://sms.aiagenthub.pl/en/mcp-tools",
    },
    { label: t("marketplace.social_hub.platform_link"), href: "https://aiagenthub.pl" },
]);
</script>

<template>
    <ToolServerPage
        name="AI Agent HUB Social Media"
        icon="📣"
        tone="rose"
        service-key="aiagenthub-social"
        :site-url="siteUrl"
        :subtitle="t('marketplace.social_hub.hero_subtitle')"
        :description="t('marketplace.social_hub.hero_description')"
        :features="features"
        :features-note="t('marketplace.social_hub.features_note')"
        :account-step="t('marketplace.social_hub.account_step')"
        :links="links"
    />
</template>
