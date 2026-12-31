<script setup>
import ToolServerPage from "@/Components/Marketplace/ToolServerPage.vue";
import { computed } from "vue";
import { useI18n } from "vue-i18n";

/** Marketplace → Higgsfield: the tool server of the image and video platform and the button that connects it. */
const { t } = useI18n();

const features = computed(() =>
    [
        { key: "images", icon: "🖼️" },
        { key: "video", icon: "🎞️" },
        { key: "editing", icon: "✂️" },
        { key: "audio", icon: "🔊" },
    ].map(({ key, icon }) => ({
        icon,
        title: t(`marketplace.higgsfield.features.${key}.title`),
        description: t(`marketplace.higgsfield.features.${key}.description`),
    })),
);

const links = computed(() => [
    { label: t("marketplace.higgsfield.video_link"), href: "https://higgsfield.ai/ai-video" },
    { label: t("marketplace.higgsfield.image_link"), href: "https://higgsfield.ai/ai-image" },
]);
</script>

<template>
    <ToolServerPage
        name="Higgsfield"
        icon="🎬"
        tone="lime"
        service-key="higgsfield"
        site-url="https://higgsfield.ai"
        :subtitle="t('marketplace.higgsfield.hero_subtitle')"
        :description="t('marketplace.higgsfield.hero_description')"
        :features="features"
        :features-note="t('marketplace.higgsfield.features_note')"
        :account-step="t('marketplace.higgsfield.account_step')"
        :links="links"
    />
</template>
