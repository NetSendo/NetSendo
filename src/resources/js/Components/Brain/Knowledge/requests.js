import { ask } from "@/Components/Brain/Tools/requests";

/** `ask` with the wording of the knowledge base: here a missing thing is always an entry. */
export async function askKnowledge(request, t) {
    const { answer, failure } = await ask(request, t);

    if (failure?.status === 404) failure.message = t("brain.projects.knowledge.gone");

    return { answer, failure };
}
