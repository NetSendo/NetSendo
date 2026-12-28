<script setup>
import ToolServerPage from "@/Components/Marketplace/ToolServerPage.vue";
import { computed } from "vue";
import { useI18n } from "vue-i18n";

/**
 * Marketplace → Aderlo Cloud: the hosting's tool server and how to connect it under
 * Brain → Tools, plus the way to NetSendo Cloud, which runs on that hosting.
 */
const { t, locale } = useI18n();

// Aderlo Cloud has Polish and German pages; every other language gets its default ones
const siteLocale = computed(() => (["pl", "de"].includes(locale.value) ? `/${locale.value}` : ""));
const siteUrl = computed(() => `https://aderlo.cloud${siteLocale.value || "/"}`);
const pricingUrl = computed(
    () => `https://netsendo.com/${["pl", "de", "es"].includes(locale.value) ? locale.value : "en"}/pricing`,
);

const features = computed(() =>
    [
        { key: "mail", icon: "✉️" },
        { key: "domains", icon: "🌐" },
        { key: "files", icon: "🗂️" },
        { key: "backups", icon: "💾" },
    ].map(({ key, icon }) => ({
        icon,
        title: t(`marketplace.aderlo.features.${key}.title`),
        description: t(`marketplace.aderlo.features.${key}.description`),
    })),
);

const links = computed(() => [
    { label: t("marketplace.aderlo.panel_link"), href: `https://aderlo.cloud${siteLocale.value}/panel/integrations` },
]);
</script>

<template>
    <ToolServerPage
        name="Aderlo Cloud"
        icon="☁️"
        tone="sky"
        server-url="https://aderlo.cloud/api/mcp"
        add-key="aderlo-cloud"
        :site-url="siteUrl"
        :subtitle="t('marketplace.aderlo.hero_subtitle')"
        :description="t('marketplace.aderlo.hero_description')"
        :features="features"
        :features-note="t('marketplace.aderlo.features_note')"
        :account-step="t('marketplace.aderlo.account_step')"
        :links="links"
    >
        <template #aside="{ buttonClass }">
            <div class="rounded-2xl bg-gradient-to-br from-sky-500/10 to-indigo-500/10 p-6 ring-1 ring-sky-500/20">
                <h3 class="font-semibold text-gray-900 dark:text-white mb-2">
                    {{ t("marketplace.aderlo.cloud_title") }}
                </h3>
                <p class="text-sm text-gray-600 dark:text-slate-400 mb-4">
                    {{ t("marketplace.aderlo.cloud_text") }}
                </p>
                <a :href="pricingUrl" target="_blank" rel="noopener" :class="buttonClass">
                    {{ t("marketplace.aderlo.cloud_button") }}
                </a>
            </div>
        </template>
    </ToolServerPage>
</template>
