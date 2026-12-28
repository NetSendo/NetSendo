import { useDateTime } from "@/Composables/useDateTime";

/** What the one-to-one correspondence components show the same way. */

// A subject of nothing but "Re:" leaves the conversation without a name
export const threadTitle = (thread) => thread.subject || thread.messages[0]?.subject || "";

/** The subject an answer goes out with. A nameless conversation's title is its "Re:" already. */
export const replySubject = (thread) => (thread.subject ? `Re: ${thread.subject}` : threadTitle(thread));

/** Day and time, with the year only when it is not the current one. */
export const formatWhen = (date) => {
    const { formatDate, formatTime } = useDateTime();
    const thisYear = new Date(date).getFullYear() === new Date().getFullYear();
    const day = formatDate(date, null, {
        day: "2-digit",
        month: "2-digit",
        year: thisYear ? undefined : "numeric",
    });
    return `${day}, ${formatTime(date)}`;
};
