<script setup>
import ToolServerPage from "@/Components/Marketplace/ToolServerPage.vue";
import { computed } from "vue";
import { useI18n } from "vue-i18n";

/**
 * The Marketplace page of a phone assistant with a tool server. Telofia and Voxiora offer the
 * same tools at their own addresses, so they share everything but the name, the look and the
 * two sentences that say what the service is.
 */
const props = defineProps({
    name: { type: String, required: true },
    // The key of the service's texts (`marketplace.<key>`) and of its one-button connection
    serviceKey: { type: String, required: true },
    // Where the service's own pages are
    host: { type: String, required: true },
    icon: { type: String, required: true },
    tone: { type: String, required: true },
});

const { t, locale } = useI18n();

// Both services have pages in the panel's four languages
const base = computed(() => `https://${props.host}/${["pl", "de", "es"].includes(locale.value) ? locale.value : "en"}`);

const features = computed(() =>
    [
        { key: "calls", icon: "📞" },
        { key: "outbound", icon: "📲" },
        { key: "contacts", icon: "📇" },
        { key: "assistant", icon: "🧠" },
    ].map(({ key, icon }) => ({
        icon,
        title: t(`marketplace.voice.features.${key}.title`),
        description: t(`marketplace.voice.features.${key}.description`),
    })),
);

const links = computed(() => [
    { label: t("marketplace.voice.panel_link", { name: props.name }), href: `${base.value}/panel/skill` },
    { label: t("marketplace.voice.docs_link", { name: props.name }), href: `${base.value}/developers` },
]);
</script>

<template>
    <ToolServerPage
        :name="name"
        :icon="icon"
        :tone="tone"
        :service-key="serviceKey"
        :site-url="base"
        :subtitle="t(`marketplace.${serviceKey}.hero_subtitle`)"
        :description="t(`marketplace.${serviceKey}.hero_description`)"
        :features="features"
        :features-note="t('marketplace.voice.features_note')"
        :account-step="t('marketplace.voice.account_step')"
        :warning="{
            title: t('marketplace.voice.consent_title'),
            text: t('marketplace.voice.consent_text', { name }),
        }"
        :links="links"
    />
</template>
