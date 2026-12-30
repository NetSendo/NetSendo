import { computed } from "vue";
import { useLicense } from "@/Composables/useLicense";

export const TITLE_MAX_LENGTH = 255;

/** Longer entries come with the semantic knowledge base (GOLD), which sends only matching chunks. */
export function useContentLimit() {
    const { can } = useLicense();

    return computed(() => (can("semantic_knowledge") ? 100000 : 10000));
}

const COLORS = {
    general: "bg-slate-100 text-slate-700 dark:bg-slate-700 dark:text-slate-300",
    brand: "bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-400",
    product: "bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400",
    audience: "bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400",
    campaign: "bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400",
    competitor: "bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400",
};

export const categoryColor = (key) => COLORS[key] || COLORS.general;

/** `projects` are the active ones, so a project that is not among them is archived. */
export const isArchived = (projectId, projects) =>
    projectId != null && !projects.some(({ id }) => id === projectId);
