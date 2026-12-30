<script setup>
import { ref, computed, onMounted, onUnmounted, nextTick, watch } from "vue";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout.vue";
import ConfirmModal from "@/Components/ConfirmModal.vue";
import { Head, usePage } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import axios from "axios";
import { useLicense } from "@/Composables/useLicense";
import { createSafeMarkdown } from "@/utils/safeMarkdown";
import StatusPill from "@/Components/Ui/StatusPill.vue";
import CallRow from "@/Components/Brain/Operator/CallRow.vue";
import ChatNotices from "@/Components/Brain/Operator/ChatNotices.vue";
import TaskCalls from "@/Components/Brain/Operator/TaskCalls.vue";
import { useOperatorState } from "@/Components/Brain/Operator/useOperatorState";
import { hasEnded, useOperatorTasks } from "@/Components/Brain/Operator/useOperatorTasks";
import ComposerFiles from "@/Components/Brain/Attachments/ComposerFiles.vue";
import MessageFiles from "@/Components/Brain/Attachments/MessageFiles.vue";
import { useAttachments } from "@/Components/Brain/Attachments/useAttachments";
import ProjectFilter from "@/Components/Brain/Projects/ProjectFilter.vue";
import PlanProject from "@/Components/Brain/Projects/PlanProject.vue";
import ProjectNotice from "@/Components/Brain/Projects/ProjectNotice.vue";
import ProjectSwitch from "@/Components/Brain/Projects/ProjectSwitch.vue";
import { useChatProject } from "@/Components/Brain/Projects/useChatProject";
import Toast from "@/Components/Ui/Toast.vue";
import { useToast } from "@/Composables/useToast";

// Replies can echo untrusted content (emails, web research, subscriber data)
const renderMarkdown = createSafeMarkdown({ breaks: true, images: false });

const { t } = useI18n();
// Voice input is part of Brain autonomy (GOLD); the chat itself is SILVER
const { can: licenceAllows, requireGold } = useLicense();

const props = defineProps({
    conversations: Array,
    settings: Object,
    // The active projects: [{ id, name }]. With none the page shows nothing about them
    projects: { type: Array, default: () => [] },
    // What may be added to a message: AttachmentStore::limits()
    attachments: { type: Object, default: () => ({ enabled: false }) },
});

// The mode the agents really work in (per-agent modes win over the global one)
const effectiveMode = computed(
    () => props.settings?.effective_mode || props.settings?.work_mode || "semi_auto",
);

// --- State ---
const conversationList = ref(props.conversations || []);
const activeConversationId = ref(null);
const isNewConversation = ref(false);
const messages = ref([]);
const newMessage = ref("");
const isLoading = ref(false);
const isLoadingConversation = ref(false);
const chatContainer = ref(null);
const showMobileConversations = ref(false);

// --- The project of a conversation ---
const { toast, showToast, dismiss: dismissToast } = useToast();
const {
    filter: projectFilter,
    filterBy: filterByProject,
    listParams,
    switchValue,
    recognised: recognisedProject,
    switching: switchingProject,
    choose: chooseProject,
    target: messageTarget,
    showProjectOf,
    startNew: startNewProject,
    answered: projectAnswered,
} = useChatProject(
    {
        projects: () => props.projects,
        conversations: conversationList,
        activeId: activeConversationId,
        isNew: isNewConversation,
        reloadList: () => refreshConversations(),
        onRefused: (message) => showToast(message, false),
    },
    t,
);
const projectSwitch = ref(null);

// An answer on its way brings its own decision, so nothing is changed until it is there
const projectLocked = computed(
    () =>
        switchingProject.value ||
        isLoading.value ||
        isLoadingConversation.value ||
        messages.value.some((msg) => msg.isStreaming),
);

const openProjectSwitch = (msg) => {
    projectSwitch.value.open();
    msg.project.used = true;
};

const chooseOtherProject = async (msg, id) => {
    if (await chooseProject(id)) msg.project.used = true;
};

// --- Editable titles ---
const editingTitleId = ref(null);
const editingTitleValue = ref("");

// --- Voice Recording ---
const isRecording = ref(false);
const isTranscribing = ref(false);
const recordingDuration = ref(0);
let mediaRecorder = null;
let audioChunks = [];
let recordingTimer = null;
let audioStream = null;

const startEditTitle = (conv) => {
    editingTitleId.value = conv.id;
    editingTitleValue.value = conv.title || "";
    nextTick(() => {
        const input = document.querySelector(`#title-input-${conv.id}`);
        if (input) input.focus();
    });
};

const saveTitle = async (conv) => {
    const newTitle = editingTitleValue.value.trim();
    editingTitleId.value = null;
    if (!newTitle || newTitle === conv.title) return;
    conv.title = newTitle;
    try {
        await axios.put(`/brain/api/conversations/${conv.id}`, {
            title: newTitle,
        });
    } catch (error) {
        // Revert on error
        await refreshConversations();
    }
};

const cancelEditTitle = () => {
    editingTitleId.value = null;
};

// --- Deleting conversations ---
const conversationToDelete = ref(null);
const deletingConversation = ref(false);
const deleteConversationError = ref("");

const askDeleteConversation = (conv) => {
    deleteConversationError.value = "";
    conversationToDelete.value = conv;
};

const closeDeleteConversation = () => {
    if (deletingConversation.value) return;
    conversationToDelete.value = null;
};

const deleteConversation = async () => {
    const conv = conversationToDelete.value;
    if (!conv) return;
    deletingConversation.value = true;
    deleteConversationError.value = "";
    try {
        await axios.delete(`/brain/api/conversations/${conv.id}`);
    } catch (error) {
        // Already gone (e.g. deleted in another tab or by an agent): just drop it from the list
        if (error.response?.status !== 404) {
            deleteConversationError.value =
                error.response?.data?.message ||
                t("brain.delete_conversation_failed");
            deletingConversation.value = false;
            return;
        }
    }
    conversationList.value = conversationList.value.filter(
        (c) => c.id !== conv.id,
    );
    if (activeConversationId.value === conv.id) {
        startNewConversation();
    }
    deletingConversation.value = false;
    conversationToDelete.value = null;
};

// --- Computed ---
const activeConversation = computed(() =>
    conversationList.value.find((c) => c.id === activeConversationId.value),
);

// --- Auto-scroll ---
const scrollToBottom = async () => {
    await nextTick();
    if (chatContainer.value) {
        chatContainer.value.scrollTop = chatContainer.value.scrollHeight;
    }
};

watch(messages, scrollToBottom, { deep: true });

// --- Tasks with connected tools ---
// Only the account owner has them, only while they are switched on and under GOLD
const page = usePage();
const seesTools = computed(() => page.props.brainTools?.enabled === true);
const usesTools = computed(() => seesTools.value && licenceAllows("brain_external_tools"));

const {
    state: operatorState,
    saving: savingOperator,
    load: loadOperatorState,
    setStopped,
} = useOperatorState();

const readOperatorState = () => {
    if (seesTools.value) loadOperatorState();
};

const taskOf = (msg) => msg.metadata?.operator_task_id ?? null;

// Message id => the task to follow under it. The message that ends a task holds its calls
// (`tool_calls`); until it is there, the last message about the task shows its live state.
const taskUnder = computed(() => {
    const answered = new Set();
    const last = new Map();

    for (const msg of messages.value) {
        const id = taskOf(msg);
        if (!id) continue;
        if (msg.tool_calls) answered.add(id);
        else last.set(id, msg.id);
    }

    return usesTools.value
        ? new Map([...last].filter(([id]) => !answered.has(id)).map(([id, msgId]) => [msgId, id]))
        : new Map();
});
const followedTasks = computed(() => [...taskUnder.value.values()]);

// While a message is on its way the list holds texts the server does not have yet
let sending = 0;
let reloadWhenSent = false;

/**
 * Shows the open conversation as the server has it now, with its project: an answer that came
 * while another thread was on the screen may have moved it.
 *
 * @param {string|number} choice  the switch when the request was sent; one made since is newer
 */
const showAgain = (conversation, choice) => {
    messages.value = conversation.messages || [];
    if (choice === switchValue.value) showProjectOf(conversation);
};

const reloadAfterTask = async () => {
    if (sending) {
        reloadWhenSent = true;
        return;
    }
    reloadWhenSent = false;

    const conversationId = activeConversationId.value;
    if (!conversationId) return;

    const choice = switchValue.value;
    try {
        const { data } = await axios.get(`/brain/api/conversations/${conversationId}`);
        if (sending) reloadWhenSent = true;
        else if (conversationId === activeConversationId.value) showAgain(data, choice);
    } catch (error) {
        // The calls stay on the page; the answer is there when the conversation is opened again
    }
};

const doneSending = () => {
    sending--;
    readOperatorState();
    if (reloadWhenSent) reloadAfterTask();
};

// Goes up when the chat shows another thread: another conversation was opened, or a new one started
let thread = 0;

/** Called when a message is sent. Tells later whether its thread is still the one on the screen. */
const threadOnScreen = () => {
    const sentFrom = thread;
    return () => thread === sentFrom;
};

/**
 * An answer came: opens its conversation, refreshes the list, and says whether the answer may be
 * shown. With another thread on the screen only the list changes.
 */
const receiveAnswer = async (id, project, sentProject, onScreen) => {
    if (!id) return onScreen();
    if (onScreen()) {
        activeConversationId.value = id;
        isNewConversation.value = false;
    }
    await refreshConversations();
    if (onScreen()) {
        projectAnswered(id, project, sentProject);
        return true;
    }
    // Left and opened again meanwhile: it was loaded without this answer
    if (id === activeConversationId.value) reloadWhenSent = true;
    return false;
};

const { tasks, failures, overdue, refresh, update, markAnswered } = useOperatorTasks(
    followedTasks,
    (id) => {
        if (followedTasks.value.includes(id)) reloadAfterTask();
        loadOperatorState();
    },
);

/** With the state: a task can be out of date because the tools were stopped somewhere else. */
const refreshTasks = () => {
    refresh();
    loadOperatorState();
};

const allowTools = async () => {
    const refused = await setStopped(false);
    if (!refused?.message) return;

    messages.value.push({
        id: Date.now(),
        role: "system",
        content: refused.message,
        created_at: new Date().toISOString(),
    });
};

/** Ties the answer of a chat request to the task it is about. */
const attachTask = (msg, task) => {
    if (!task) return;
    if (hasEnded(task)) markAnswered(task.id);
    msg.metadata = { operator_task_id: task.id };
};

// A new call waits: the owner should see it without looking for it
const waitingCalls = computed(() =>
    followedTasks.value
        .flatMap((id) => tasks[id]?.calls ?? [])
        .filter((call) => call.outcome === "pending")
        .map((call) => call.id),
);

// To the top of the card: what is to be approved comes before the buttons
const showFirstWaiting = async () => {
    await nextTick();
    const card = chatContainer.value?.querySelector("[data-waiting-call]");
    if (!card) return;

    const box = chatContainer.value;
    box.scrollTop += card.getBoundingClientRect().top - box.getBoundingClientRect().top - 8;
};

watch(
    () => waitingCalls.value.join(),
    (now, before) => {
        const known = before.split(",");
        // Not when one is only decided: the next card must not move under the hand
        if (waitingCalls.value.some((id) => !known.includes(String(id)))) showFirstWaiting();
        loadOperatorState();
    },
);

onMounted(readOperatorState);

// --- Voice Recording Methods ---
const startRecording = async () => {
    if (!licenceAllows("brain_autonomy")) {
        requireGold("brain_autonomy");
        return;
    }
    try {
        audioStream = await navigator.mediaDevices.getUserMedia({
            audio: true,
        });

        // Determine supported mime type
        const mimeType = MediaRecorder.isTypeSupported("audio/webm")
            ? "audio/webm"
            : MediaRecorder.isTypeSupported("audio/ogg")
              ? "audio/ogg"
              : "";

        mediaRecorder = new MediaRecorder(
            audioStream,
            mimeType ? { mimeType } : {},
        );
        audioChunks = [];

        mediaRecorder.ondataavailable = (event) => {
            if (event.data.size > 0) {
                audioChunks.push(event.data);
            }
        };

        mediaRecorder.onstop = () => {
            const blob = new Blob(audioChunks, {
                type: mediaRecorder.mimeType || "audio/webm",
            });
            sendVoiceMessage(blob);

            // Stop all audio tracks
            if (audioStream) {
                audioStream.getTracks().forEach((track) => track.stop());
                audioStream = null;
            }
        };

        mediaRecorder.start();
        isRecording.value = true;
        recordingDuration.value = 0;

        recordingTimer = setInterval(() => {
            recordingDuration.value++;
        }, 1000);
    } catch (error) {
        console.error("Microphone access denied:", error);
        // Show error in chat
        messages.value.push({
            id: Date.now(),
            role: "system",
            content: t(
                "brain.voice.mic_permission_denied",
                "Brak dostępu do mikrofonu. Sprawdź ustawienia przeglądarki.",
            ),
            created_at: new Date().toISOString(),
        });
    }
};

const stopRecording = () => {
    if (mediaRecorder && mediaRecorder.state !== "inactive") {
        mediaRecorder.stop();
    }
    isRecording.value = false;
    clearInterval(recordingTimer);
    recordingTimer = null;
};

const formatRecordingTime = (seconds) => {
    const m = Math.floor(seconds / 60)
        .toString()
        .padStart(2, "0");
    const s = (seconds % 60).toString().padStart(2, "0");
    return `${m}:${s}`;
};

const sendVoiceMessage = async (blob) => {
    if (!blob || blob.size === 0) return;

    const target = messageTarget();
    const onScreen = threadOnScreen();
    isTranscribing.value = true;
    isLoading.value = true;
    sending++;

    // Add a placeholder user message
    const userMsgId = Date.now();
    messages.value.push({
        id: userMsgId,
        role: "user",
        content: t("brain.voice.transcribing", "Transkrypcja..."),
        created_at: new Date().toISOString(),
        isVoice: true,
    });

    try {
        const csrfToken =
            document.querySelector('meta[name="csrf-token"]')?.content || "";

        // Determine extension from mime type
        const ext = blob.type.includes("ogg") ? "ogg" : "webm";

        const formData = new FormData();
        formData.append("audio", blob, `voice.${ext}`);
        if (target.conversation_id) {
            formData.append("conversation_id", target.conversation_id);
        }
        if (target.force_new) {
            formData.append("force_new", "1");
        }
        if (target.project) {
            formData.append("project", target.project);
        }

        const response = await axios.post("/brain/api/chat/voice", formData, {
            headers: {
                "Content-Type": "multipart/form-data",
                "X-CSRF-TOKEN": csrfToken,
            },
        });

        const data = response.data;

        // Update placeholder with actual transcribed text
        const userMsg = messages.value.find((m) => m.id === userMsgId);
        if (userMsg) {
            userMsg.content = "🎤 " + (data.transcribed_text || "...");
        }

        if (!(await receiveAnswer(data.conversation_id, data.project, target.project, onScreen))) return;

        // Add assistant response
        const reply = {
            id: Date.now() + 1,
            role: "assistant",
            content: data.message || data.response || "",
            model_used: data.model || null,
            plan: data.plan || null,
            project: data.project ?? null,
            created_at: new Date().toISOString(),
        };
        attachTask(reply, data.operator_task);
        messages.value.push(reply);
    } catch (error) {
        console.error("Voice message error:", error);
        if (!onScreen()) return;

        // Update placeholder with error
        const userMsg = messages.value.find((m) => m.id === userMsgId);
        if (userMsg) {
            userMsg.content =
                "🎤 " +
                t(
                    "brain.voice.transcription_failed",
                    "Nie udało się transkrybować wiadomości głosowej.",
                );
        }

        const refused = error.response?.data;
        const errorMsg = refused?.error || refused?.errors?.project?.[0] || error.message;
        messages.value.push({
            id: Date.now() + 1,
            role: "system",
            content: errorMsg,
            created_at: new Date().toISOString(),
        });
    } finally {
        isLoading.value = false;
        isTranscribing.value = false;
        doneSending();
    }
};

// Cleanup on unmount
onUnmounted(() => {
    if (recordingTimer) clearInterval(recordingTimer);
    if (audioStream) {
        audioStream.getTracks().forEach((track) => track.stop());
    }
});

// --- Files of the message being written ---
const {
    items: composerFiles,
    accept: acceptedFiles,
    add: addFiles,
    remove: removeFile,
    clear: clearFiles,
    readyIds,
    readyFiles,
    isUploading,
    hasReady,
} = useAttachments(props.attachments);
const fileInput = ref(null);
const isDraggingFiles = ref(false);

const canSend = computed(
    () => (newMessage.value.trim() !== "" || hasReady.value) && !isUploading.value && !isLoading.value,
);

const onFilesChosen = (event) => {
    addFiles(event.target.files);
    // So that the same file can be chosen again
    event.target.value = "";
};

const carriesFiles = (event) =>
    props.attachments.enabled && Array.from(event.dataTransfer?.types ?? []).includes("Files");

// Dragged text is left to the browser
const onDragOver = (event) => {
    if (!carriesFiles(event)) return;
    event.preventDefault();
    isDraggingFiles.value = true;
};

const onDragLeave = (event) => {
    // Moving over what is inside the chat leaves elements too
    if (!event.currentTarget.contains(event.relatedTarget)) isDraggingFiles.value = false;
};

const onDrop = (event) => {
    isDraggingFiles.value = false;
    if (!carriesFiles(event)) return;
    event.preventDefault();
    addFiles(event.dataTransfer.files);
};

const onPaste = (event) => {
    const files = Array.from(event.clipboardData?.files ?? []);
    if (!props.attachments.enabled || !files.length) return;

    // Text copied from an office program comes with a picture of it, and the text is what is
    // meant. A copied file comes with its name as the text.
    const lines = event.clipboardData.getData("text/plain").split(/[\r\n]+/).filter((line) => line.trim());
    if (lines.some((line) => !files.some((file) => line.trim().endsWith(file.name)))) return;

    event.preventDefault();
    addFiles(files);
};

const noticesOf = (msg) => msg.notices ?? msg.metadata?.file_notices ?? [];

// --- API Methods ---
const showSystemMessage = (content) => {
    messages.value.push({
        id: Date.now() + 2,
        role: "system",
        content,
        created_at: new Date().toISOString(),
    });
};

/** Nobody should be left with an empty bubble: when no sentence came for it, an error takes its place. */
const replaceEmptyAnswer = (msgId) => {
    const msg = messages.value.find((m) => m.id === msgId);
    if (!msg || msg.content.trim() || msg.plan || taskOf(msg)) return;

    messages.value = messages.value.filter((m) => m.id !== msgId);
    showSystemMessage(t("brain.error_generic", "Wystąpił błąd. Spróbuj ponownie."));
};

const sendMessage = async () => {
    if (!canSend.value) return;

    const text = newMessage.value.trim();
    // Kept for the second way of sending, because the row of files is emptied now
    const fileIds = readyIds.value;
    // Also for both ways: what is open or picked can change while the first one waits
    const target = messageTarget();
    const onScreen = threadOnScreen();

    // Add user message to chat
    messages.value.push({
        id: Date.now(),
        role: "user",
        content: text,
        attachments: readyFiles.value,
        created_at: new Date().toISOString(),
    });

    newMessage.value = "";
    clearFiles();
    isLoading.value = true;
    sending++;

    // Create empty assistant message for streaming
    const assistantMsgId = Date.now() + 1;
    const assistantMsg = {
        id: assistantMsgId,
        role: "assistant",
        content: "",
        model_used: null,
        plan: null,
        created_at: new Date().toISOString(),
        isStreaming: true,
    };

    try {
        // Get CSRF token from meta tag or cookie
        const csrfToken =
            document.querySelector('meta[name="csrf-token"]')?.content || "";

        const response = await fetch("/brain/api/chat/stream", {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
                Accept: "text/event-stream",
                "X-CSRF-TOKEN": csrfToken,
                "X-Requested-With": "XMLHttpRequest",
            },
            body: JSON.stringify({
                message: text,
                attachments: fileIds,
                ...target,
            }),
        });

        if (!response.ok) {
            // Refused for its files: the other way of sending would only hear the same
            const refused = response.status === 422 ? await response.json().catch(() => null) : null;
            if (refused?.reason && refused.message) {
                if (onScreen()) showSystemMessage(refused.message);
                return;
            }

            throw new Error(`HTTP ${response.status}`);
        }
        // A refused field answers this kind of request with a redirect; the other way of sending says why
        if (response.redirected) throw new Error("Refused");

        // Push the empty assistant message — typing dots disappear, streaming text appears
        // Without it the text that streams in has nowhere to go, so it stays out of another thread
        if (onScreen()) messages.value.push(assistantMsg);
        isLoading.value = false; // Hide typing dots, streaming message is now visible

        const reader = response.body.getReader();
        const decoder = new TextDecoder();
        let buffer = "";
        // The server has answered: a connection lost after that is no reason to ask again
        let answered = false;

        while (!answered) {
            const { done, value } = await reader.read();
            if (done) break;

            buffer += decoder.decode(value, { stream: true });
            const lines = buffer.split("\n");
            // Keep the last (potentially incomplete) line in buffer
            buffer = lines.pop() || "";

            for (const line of lines) {
                const trimmed = line.trim();
                if (!trimmed.startsWith("data: ")) continue;

                const payload = trimmed.slice(6);
                try {
                    const json = JSON.parse(payload);

                    if (json.done) {
                        answered = true;

                        // Nothing was said: this is the sentence stored as the answer
                        const silent = messages.value.find(
                            (m) => m.id === assistantMsgId,
                        );
                        if (json.message && silent && !silent.content.trim()) {
                            silent.content = json.message;
                        }

                        // Stream complete — update metadata
                        if (!(await receiveAnswer(json.conversation_id, json.project, target.project, onScreen))) break;

                        if (json.title) {
                            const conv = conversationList.value.find(
                                (c) =>
                                    c.id ===
                                    (json.conversation_id ||
                                        activeConversationId.value),
                            );
                            if (conv) conv.title = json.title;
                        }

                        // Update assistant message metadata
                        const msg = messages.value.find(
                            (m) => m.id === assistantMsgId,
                        );
                        if (msg) {
                            msg.model_used = json.model || null;
                            msg.plan = json.plan || null;
                            msg.notices = json.notices ?? [];
                            msg.project = json.project ?? null;
                            msg.isStreaming = false;
                            attachTask(msg, json.operator_task);
                        }
                    } else if (json.delta) {
                        // Append text chunk to streaming message
                        const msg = messages.value.find(
                            (m) => m.id === assistantMsgId,
                        );
                        if (msg) {
                            msg.content += json.delta;
                            scrollToBottom();
                        }
                    }
                } catch (e) {
                    // Skip malformed JSON lines
                }
            }
        }

        replaceEmptyAnswer(assistantMsgId);

        // Ensure streaming flag is off
        const finalMsg = messages.value.find((m) => m.id === assistantMsgId);
        if (finalMsg) finalMsg.isStreaming = false;
    } catch (error) {
        // Streaming failed — fall back to synchronous
        try {
            const fallbackResponse = await axios.post("/brain/api/chat", {
                message: text,
                attachments: fileIds,
                ...target,
            });

            const data = fallbackResponse.data;

            if (!(await receiveAnswer(data.conversation_id, data.project, target.project, onScreen))) return;

            if (data.title) {
                const conv = conversationList.value.find(
                    (c) =>
                        c.id ===
                        (data.conversation_id || activeConversationId.value),
                );
                if (conv) conv.title = data.title;
            }

            // If the streaming message was already pushed, update it
            const existingMsg = messages.value.find(
                (m) => m.id === assistantMsgId,
            );
            if (existingMsg) {
                existingMsg.content = data.response || data.message || "";
                existingMsg.model_used = data.model || null;
                existingMsg.plan = data.plan || null;
                existingMsg.notices = data.notices ?? [];
                existingMsg.project = data.project ?? null;
                existingMsg.isStreaming = false;
                attachTask(existingMsg, data.operator_task);
            } else {
                const reply = {
                    id: assistantMsgId,
                    role: "assistant",
                    content: data.response || data.message || "",
                    model_used: data.model || null,
                    plan: data.plan || null,
                    notices: data.notices ?? [],
                    project: data.project ?? null,
                    created_at: new Date().toISOString(),
                };
                attachTask(reply, data.operator_task);
                messages.value.push(reply);
            }
            replaceEmptyAnswer(assistantMsgId);
        } catch (fallbackError) {
            if (!onScreen()) return;

            const refused = fallbackError.response?.data;
            // An answer that broke off before its first word
            messages.value = messages.value.filter((m) => m.id !== assistantMsgId || m.content.trim());
            const brokenOff = messages.value.find((m) => m.id === assistantMsgId);
            if (brokenOff) brokenOff.isStreaming = false;

            showSystemMessage(
                refused?.error ||
                    (refused?.reason && refused.message) ||
                    refused?.errors?.project?.[0] ||
                    t(
                        "brain.error_generic",
                        "Wystąpił błąd. Spróbuj ponownie.",
                    ),
            );
        }
    } finally {
        isLoading.value = false;
        doneSending();
    }
};

const loadConversation = async (conversationId) => {
    if (conversationId === activeConversationId.value) {
        // On a phone the list covers the chat, and this is the way back after using the filter
        showMobileConversations.value = false;
        return;
    }

    thread++;
    // Another conversation can be opened before this one answers, and must not get its messages
    const onScreen = threadOnScreen();
    activeConversationId.value = conversationId;
    isLoadingConversation.value = true;
    showMobileConversations.value = false;
    showProjectOf(conversationList.value.find((c) => c.id === conversationId));
    readOperatorState();

    try {
        const response = await axios.get(
            `/brain/api/conversations/${conversationId}`,
        );
        if (!onScreen()) return;
        messages.value = response.data.messages || [];
        showProjectOf(response.data);
    } catch (error) {
        if (onScreen()) messages.value = [];
    } finally {
        if (onScreen()) isLoadingConversation.value = false;
    }
};

const startNewConversation = () => {
    thread++;
    activeConversationId.value = null;
    isNewConversation.value = true;
    // The one that was still loading does not end this any more
    isLoadingConversation.value = false;
    messages.value = [];
    showMobileConversations.value = false;
    startNewProject();
};

const refreshConversations = async () => {
    const filter = projectFilter.value;
    try {
        const response = await axios.get("/brain/api/conversations", { params: listParams() });
        // Another project may have been chosen in the filter meanwhile
        if (filter !== projectFilter.value) return;
        conversationList.value = response.data.data || response.data || [];
    } catch (error) {
        // Silent for everyone but the filter, which goes back to what the list shows
        return error;
    }
};

const handleKeyDown = (e) => {
    if (e.key === "Enter" && !e.shiftKey) {
        e.preventDefault();
        sendMessage();
    }
};

// --- Plan Actions ---
// The buttons go away once a decision is sent, and the chat says what happens next. The
// plan's result is posted into this conversation when the run finishes.
const decidePlan = async (msg, approved) => {
    const planId = msg.plan?.id;
    if (!planId) return;
    msg.plan = null;
    try {
        const response = await axios.post(`/brain/api/plans/${planId}/approve`, {
            approved,
            reason: approved ? undefined : "User rejected from UI",
        });
        messages.value.push({
            id: Date.now(),
            role: "system",
            content: approved
                ? response.data?.message ||
                  t("brain.plan.queued", "Plan zatwierdzony — wykonuję w tle.")
                : t("brain.plan.rejected", "Plan odrzucony."),
            created_at: new Date().toISOString(),
        });
        if (approved && activeConversationId.value) {
            // Pick up the result message the run posts into this conversation
            const conversationId = activeConversationId.value;
            setTimeout(() => refreshActiveConversation(conversationId), 15000);
        }
    } catch (error) {
        messages.value.push({
            id: Date.now(),
            role: "system",
            content:
                error.response?.data?.error ||
                t("brain.plan.decision_failed", "Nie udało się zapisać decyzji."),
            created_at: new Date().toISOString(),
        });
    }
};

const refreshActiveConversation = async (conversationId) => {
    if (conversationId !== activeConversationId.value) return;
    const choice = switchValue.value;
    try {
        const response = await axios.get(
            `/brain/api/conversations/${conversationId}`,
        );
        if (conversationId === activeConversationId.value) showAgain(response.data, choice);
    } catch (error) {
        // keep the current messages
    }
};

// --- Format helpers ---
const formatTime = (dateStr) => {
    if (!dateStr) return "";
    const d = new Date(dateStr);
    return d.toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" });
};

const formatDate = (dateStr) => {
    if (!dateStr) return "";
    const d = new Date(dateStr);
    const today = new Date();
    if (d.toDateString() === today.toDateString()) {
        return t("brain.today", "Dziś");
    }
    const yesterday = new Date(today);
    yesterday.setDate(yesterday.getDate() - 1);
    if (d.toDateString() === yesterday.toDateString()) {
        return t("brain.yesterday", "Wczoraj");
    }
    return d.toLocaleDateString();
};

const getLastMessage = (conversation) => {
    if (conversation.messages && conversation.messages.length > 0) {
        const msg = conversation.messages[0];
        if (!msg.content?.trim() && msg.attachments_count > 0) {
            return t("brain.attachments.files_count", { count: msg.attachments_count }, msg.attachments_count);
        }
        return (
            msg.content?.substring(0, 60) +
                (msg.content?.length > 60 ? "..." : "") || ""
        );
    }
    return t("brain.no_messages", "Brak wiadomości");
};
</script>

<template>
    <Head :title="t('brain.title', 'NetSendo Brain')" />
    <AuthenticatedLayout>
        <template #header>
            <!-- The switch needs room for the name of a project, so it may go under the title -->
            <div class="flex items-center justify-between" :class="{ 'flex-wrap gap-x-4 gap-y-2': projects.length }">
                <div class="flex items-center gap-3">
                    <div
                        class="flex h-10 w-10 items-center justify-center rounded-xl bg-gradient-to-br from-cyan-500 to-blue-600 shadow-lg shadow-cyan-500/25"
                    >
                        <svg
                            class="h-5 w-5 text-white"
                            fill="none"
                            stroke="currentColor"
                            viewBox="0 0 24 24"
                        >
                            <path
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                stroke-width="2"
                                d="M9.75 3.104v5.714a2.25 2.25 0 01-.659 1.591L5 14.5M9.75 3.104c-.251.023-.501.05-.75.082m.75-.082a24.301 24.301 0 014.5 0m0 0v5.714a2.25 2.25 0 00.659 1.591L19 14.5M14.25 3.104c.251.023.501.05.75.082M19 14.5l-2.47 2.47a2.25 2.25 0 01-1.59.659H9.06a2.25 2.25 0 01-1.591-.659L5 14.5m14 0V17a2 2 0 01-2 2H7a2 2 0 01-2-2v-2.5"
                            />
                        </svg>
                    </div>
                    <div>
                        <h1
                            class="text-2xl font-bold text-slate-900 dark:text-white"
                        >
                            {{ t("brain.title", "NetSendo Brain") }}
                        </h1>
                        <p class="text-sm text-slate-500 dark:text-slate-400">
                            {{
                                t(
                                    "brain.subtitle",
                                    "Twój asystent AI do marketingu",
                                )
                            }}
                        </p>
                    </div>
                </div>
                <div class="flex min-w-0 flex-wrap items-center gap-2">
                    <!-- Not Brain's own work mode, which stands next to it -->
                    <StatusPill
                        v-if="usesTools && operatorState"
                        wrap
                        :tone="operatorState.mode === 'auto' ? 'warning' : 'neutral'"
                    >
                        <template v-if="operatorState.mode === 'auto'">{{ t("brain.operator.chat.tools_auto") }}</template>
                        <template v-else>{{ t("brain.operator.chat.tools_ask") }}</template>
                    </StatusPill>
                    <span
                        class="rounded-full px-3 py-1 text-xs font-medium"
                        :class="{
                            'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400':
                                effectiveMode === 'autonomous',
                            'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400':
                                effectiveMode === 'semi_auto',
                            'bg-slate-100 text-slate-700 dark:bg-slate-700 dark:text-slate-300':
                                effectiveMode === 'manual',
                            'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-300':
                                effectiveMode === 'mixed',
                        }"
                        :title="
                            effectiveMode === 'mixed'
                                ? t('brain.mode.mixed_hint', 'Agenci pracują w różnych trybach — zobacz Ustawienia → Tryby agentów')
                                : ''
                        "
                    >
                        {{
                            effectiveMode === "autonomous"
                                ? t("brain.mode.autonomous", "Autonomiczny")
                                : effectiveMode === "semi_auto"
                                  ? t("brain.mode.semi_auto", "Półautomatyczny")
                                  : effectiveMode === "mixed"
                                    ? t("brain.mode.mixed", "Mieszany")
                                    : t("brain.mode.manual", "Doradczy")
                        }}
                    </span>
                    <ProjectSwitch
                        v-if="projects.length"
                        ref="projectSwitch"
                        :projects="projects"
                        :model-value="switchValue"
                        :recognised="recognisedProject"
                        :disabled="projectLocked"
                        @update:model-value="chooseProject"
                    />
                    <!-- Mobile toggle -->
                    <button
                        class="rounded-lg bg-white/10 p-2 text-slate-400 hover:text-white lg:hidden"
                        @click="
                            showMobileConversations = !showMobileConversations
                        "
                    >
                        <svg
                            class="h-5 w-5"
                            fill="none"
                            stroke="currentColor"
                            viewBox="0 0 24 24"
                        >
                            <path
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                stroke-width="2"
                                d="M4 6h16M4 12h16M4 18h16"
                            />
                        </svg>
                    </button>
                </div>
            </div>
        </template>

        <div class="flex h-[calc(100vh-180px)] gap-4">
            <!-- Conversation List (Left Panel) -->
            <div
                class="w-72 flex-shrink-0 overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-800"
                :class="{
                    'fixed inset-0 z-50 w-full lg:relative lg:w-72':
                        showMobileConversations,
                    'hidden lg:block': !showMobileConversations,
                }"
            >
                <div class="flex h-full flex-col">
                    <!-- New Conversation Button -->
                    <div
                        class="border-b border-slate-200 p-3 dark:border-slate-700"
                    >
                        <div v-if="projects.length" class="mb-2 flex items-center gap-2">
                            <ProjectFilter
                                class="min-w-0 flex-1"
                                :projects="projects"
                                :model-value="projectFilter"
                                :all-label="t('brain.projects.knowledge.all')"
                                :none-label="t('brain.projects.chat.none')"
                                @update:model-value="filterByProject"
                            />
                            <!-- On a phone the list covers the chat, and the filter can hide the open conversation -->
                            <button
                                type="button"
                                :aria-label="t('common.close')"
                                :title="t('common.close')"
                                class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl text-slate-600 hover:bg-slate-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-500 lg:hidden dark:text-slate-300 dark:hover:bg-slate-700/60"
                                @click="showMobileConversations = false"
                            >
                                <svg
                                    aria-hidden="true"
                                    class="h-5 w-5"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2"
                                    viewBox="0 0 24 24"
                                >
                                    <path stroke-linecap="round" d="M6 6l12 12M18 6L6 18" />
                                </svg>
                            </button>
                        </div>
                        <button
                            @click="startNewConversation"
                            class="flex w-full items-center justify-center gap-2 rounded-lg bg-gradient-to-r from-cyan-500 to-blue-600 px-4 py-2.5 text-sm font-medium text-white shadow-lg shadow-cyan-500/25 transition-all hover:shadow-xl hover:shadow-cyan-500/30"
                        >
                            <svg
                                class="h-4 w-4"
                                fill="none"
                                stroke="currentColor"
                                viewBox="0 0 24 24"
                            >
                                <path
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    stroke-width="2"
                                    d="M12 4v16m8-8H4"
                                />
                            </svg>
                            {{
                                t("brain.new_conversation", "Nowa konwersacja")
                            }}
                        </button>
                    </div>

                    <!-- Conversations -->
                    <div class="flex-1 overflow-y-auto p-2">
                        <div
                            v-for="conv in conversationList"
                            :key="conv.id"
                            @click="
                                editingTitleId !== conv.id &&
                                loadConversation(conv.id)
                            "
                            class="group mb-1 cursor-pointer rounded-lg px-3 py-2.5 transition-all"
                            :class="{
                                'bg-gradient-to-r from-cyan-500/10 to-blue-500/10 text-slate-900 dark:text-white':
                                    conv.id === activeConversationId,
                                'text-slate-600 hover:bg-slate-50 dark:text-slate-400 dark:hover:bg-slate-700/50':
                                    conv.id !== activeConversationId,
                            }"
                        >
                            <div class="flex items-center justify-between">
                                <!-- Editable title -->
                                <input
                                    v-if="editingTitleId === conv.id"
                                    :id="`title-input-${conv.id}`"
                                    v-model="editingTitleValue"
                                    class="flex-1 truncate rounded border border-cyan-500 bg-transparent px-1 py-0 text-sm font-medium text-slate-900 outline-none dark:text-white"
                                    @blur="saveTitle(conv)"
                                    @keydown.enter.prevent="saveTitle(conv)"
                                    @keydown.escape.prevent="cancelEditTitle()"
                                    @click.stop
                                />
                                <p
                                    v-else
                                    class="truncate text-sm font-medium"
                                    :class="{
                                        'text-slate-900 dark:text-white':
                                            conv.id === activeConversationId,
                                        'text-slate-700 dark:text-slate-300':
                                            conv.id !== activeConversationId,
                                    }"
                                    @dblclick.stop="startEditTitle(conv)"
                                >
                                    {{
                                        conv.title ||
                                        t("brain.untitled", "Bez tytułu")
                                    }}
                                </p>
                                <div
                                    class="ml-2 flex flex-shrink-0 items-center gap-1"
                                >
                                    <!-- Edit button (visible on hover) -->
                                    <button
                                        v-if="editingTitleId !== conv.id"
                                        @click.stop="startEditTitle(conv)"
                                        class="inline-block rounded p-0.5 text-slate-400 hover:text-cyan-500 focus-visible:inline-block lg:hidden lg:group-hover:inline-block"
                                        :title="
                                            t(
                                                'brain.edit_title',
                                                'Edytuj tytuł',
                                            )
                                        "
                                    >
                                        <svg
                                            class="h-3 w-3"
                                            fill="none"
                                            stroke="currentColor"
                                            viewBox="0 0 24 24"
                                        >
                                            <path
                                                stroke-linecap="round"
                                                stroke-linejoin="round"
                                                stroke-width="2"
                                                d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"
                                            />
                                        </svg>
                                    </button>
                                    <!-- Delete button (visible on hover) -->
                                    <button
                                        v-if="editingTitleId !== conv.id"
                                        @click.stop="askDeleteConversation(conv)"
                                        class="inline-block rounded p-0.5 text-slate-400 hover:text-rose-500 focus-visible:inline-block lg:hidden lg:group-hover:inline-block"
                                        :title="t('brain.delete_conversation')"
                                        :aria-label="t('brain.delete_conversation')"
                                    >
                                        <svg
                                            class="h-3 w-3"
                                            fill="none"
                                            stroke="currentColor"
                                            viewBox="0 0 24 24"
                                        >
                                            <path
                                                stroke-linecap="round"
                                                stroke-linejoin="round"
                                                stroke-width="2"
                                                d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"
                                            />
                                        </svg>
                                    </button>
                                    <span class="text-xs text-slate-400">
                                        {{
                                            formatDate(
                                                conv.last_activity_at ||
                                                    conv.created_at,
                                            )
                                        }}
                                    </span>
                                </div>
                            </div>
                            <p
                                class="mt-0.5 truncate text-xs text-slate-400 dark:text-slate-500"
                            >
                                {{ getLastMessage(conv) }}
                            </p>
                            <p
                                v-if="projects.length"
                                class="mt-0.5 truncate text-xs text-slate-500 dark:text-slate-400"
                            >
                                {{ conv.project?.name ?? t("brain.projects.chat.no_project") }}
                            </p>
                        </div>
                        <p
                            v-if="!conversationList.length"
                            class="px-3 py-8 text-center text-sm text-slate-400"
                        >
                            {{
                                t(
                                    "brain.no_conversations",
                                    "Brak konwersacji. Rozpocznij nową!",
                                )
                            }}
                        </p>
                    </div>
                </div>
            </div>

            <!-- Chat Area (Center Panel) -->
            <div
                class="relative flex flex-1 flex-col overflow-hidden rounded-xl border border-slate-200 bg-white [container-type:size] dark:border-slate-700 dark:bg-slate-800"
                @dragover="onDragOver"
                @dragleave="onDragLeave"
                @drop="onDrop"
            >
                <!-- The drag goes on under it, so it must not catch the pointer -->
                <div
                    v-if="isDraggingFiles"
                    class="pointer-events-none absolute inset-0 z-20 flex items-center justify-center rounded-xl border-2 border-dashed border-cyan-500 bg-cyan-50/90 p-4 text-center text-sm font-medium text-cyan-700 dark:bg-slate-900/90 dark:text-cyan-300"
                >
                    {{ t("brain.attachments.drop_here") }}
                </div>

                <ChatNotices
                    v-if="operatorState"
                    :state="operatorState"
                    :saving="savingOperator"
                    :decides="usesTools"
                    :shown-tasks="followedTasks"
                    :in-conversation="messages.length > 0 || isLoadingConversation"
                    @allow="allowTools"
                    @changed="loadOperatorState"
                />

                <!-- Chat Messages -->
                <div
                    ref="chatContainer"
                    class="flex-1 overflow-y-auto p-4 space-y-4 [container-type:size]"
                >
                    <!-- Empty State -->
                    <div
                        v-if="!messages.length && !isLoadingConversation"
                        class="flex h-full flex-col items-center justify-center text-center"
                    >
                        <div
                            class="mb-6 flex h-20 w-20 items-center justify-center rounded-2xl bg-gradient-to-br from-cyan-500/10 to-blue-600/10"
                        >
                            <svg
                                class="h-10 w-10 text-cyan-500"
                                fill="none"
                                stroke="currentColor"
                                viewBox="0 0 24 24"
                            >
                                <path
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    stroke-width="1.5"
                                    d="M9.75 3.104v5.714a2.25 2.25 0 01-.659 1.591L5 14.5M9.75 3.104c-.251.023-.501.05-.75.082m.75-.082a24.301 24.301 0 014.5 0m0 0v5.714a2.25 2.25 0 00.659 1.591L19 14.5M14.25 3.104c.251.023.501.05.75.082M19 14.5l-2.47 2.47a2.25 2.25 0 01-1.59.659H9.06a2.25 2.25 0 01-1.591-.659L5 14.5m14 0V17a2 2 0 01-2 2H7a2 2 0 01-2-2v-2.5"
                                />
                            </svg>
                        </div>
                        <h3
                            class="mb-2 text-lg font-semibold text-slate-900 dark:text-white"
                        >
                            {{
                                t(
                                    "brain.welcome_title",
                                    "Witaj w NetSendo Brain!",
                                )
                            }}
                        </h3>
                        <p
                            class="max-w-md text-sm text-slate-500 dark:text-slate-400"
                        >
                            {{
                                t(
                                    "brain.welcome_text",
                                    "Zapytaj o kampanie, subskrybentów, statystyki lub wydaj polecenie — pomogę Ci z marketingiem.",
                                )
                            }}
                        </p>
                        <div class="mt-6 flex flex-wrap justify-center gap-2">
                            <button
                                v-for="suggestion in [
                                    t(
                                        'brain.suggestion_1',
                                        'Pokaż statystyki kampanii',
                                    ),
                                    t(
                                        'brain.suggestion_2',
                                        'Ile mam subskrybentów?',
                                    ),
                                    t(
                                        'brain.suggestion_3',
                                        'Utwórz nową kampanię',
                                    ),
                                ]"
                                :key="suggestion"
                                @click="
                                    newMessage = suggestion;
                                    sendMessage();
                                "
                                class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs text-slate-600 transition-all hover:border-cyan-500 hover:text-cyan-600 dark:border-slate-600 dark:bg-slate-700 dark:text-slate-300 dark:hover:border-cyan-500 dark:hover:text-cyan-400"
                            >
                                {{ suggestion }}
                            </button>
                        </div>
                    </div>

                    <!-- Loading Conversation -->
                    <div
                        v-if="isLoadingConversation"
                        class="flex h-full items-center justify-center"
                    >
                        <div
                            class="h-8 w-8 animate-spin rounded-full border-2 border-cyan-500 border-t-transparent"
                        ></div>
                    </div>

                    <!-- Messages -->
                    <template v-if="!isLoadingConversation">
                        <div
                            v-for="msg in messages"
                            :key="msg.id"
                            class="flex"
                            :class="{
                                'justify-end': msg.role === 'user',
                                'justify-start': msg.role === 'assistant',
                                'justify-center': msg.role === 'system',
                            }"
                        >
                            <!-- User Message -->
                            <div
                                v-if="msg.role === 'user'"
                                class="max-w-[70%] rounded-2xl rounded-br-md bg-gradient-to-r from-cyan-500 to-blue-600 px-4 py-3 text-sm text-white shadow-lg shadow-cyan-500/10"
                            >
                                <MessageFiles
                                    v-if="msg.attachments?.length"
                                    :files="msg.attachments"
                                    :class="{ 'mb-2': msg.content }"
                                />
                                <p v-if="msg.content" class="whitespace-pre-wrap">
                                    {{ msg.content }}
                                </p>
                                <p
                                    class="mt-1 text-right text-[10px] text-cyan-100/70"
                                >
                                    {{ formatTime(msg.created_at) }}
                                </p>
                            </div>

                            <!-- Assistant Message -->
                            <div
                                v-else-if="msg.role === 'assistant'"
                                :class="
                                    msg.tool_calls?.length || taskUnder.has(msg.id)
                                        ? 'w-full min-w-0 xl:w-[80%]'
                                        : 'max-w-[70%]'
                                "
                            >
                                <ProjectNotice
                                    v-if="projects.length && msg.project?.notice"
                                    class="mb-2"
                                    :project="msg.project"
                                    :disabled="projectLocked"
                                    @change="openProjectSwitch(msg)"
                                    @choose="chooseOtherProject(msg, $event)"
                                />
                                <div
                                    class="rounded-2xl rounded-bl-md border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-800 dark:border-slate-600 dark:bg-slate-700/50 dark:text-slate-200"
                                >
                                    <div class="flex items-start gap-2">
                                        <div
                                            class="mt-0.5 flex h-5 w-5 flex-shrink-0 items-center justify-center rounded-full bg-gradient-to-br from-cyan-500 to-blue-600"
                                        >
                                            <svg
                                                class="h-3 w-3 text-white"
                                                fill="none"
                                                stroke="currentColor"
                                                viewBox="0 0 24 24"
                                            >
                                                <path
                                                    stroke-linecap="round"
                                                    stroke-linejoin="round"
                                                    stroke-width="2"
                                                    d="M13 10V3L4 14h7v7l9-11h-7z"
                                                />
                                            </svg>
                                        </div>
                                        <div class="flex-1">
                                            <div
                                                class="brain-markdown"
                                                :class="{
                                                    inline: msg.isStreaming,
                                                }"
                                                v-html="
                                                    renderMarkdown(msg.content)
                                                "
                                            ></div>
                                            <span
                                                v-if="msg.isStreaming"
                                                class="streaming-cursor"
                                                >▊</span
                                            >
                                        </div>
                                    </div>
                                    <div
                                        class="mt-1 flex items-center justify-between"
                                    >
                                        <span
                                            v-if="msg.model_used"
                                            class="rounded bg-slate-200/50 px-1.5 py-0.5 text-[9px] font-medium text-slate-400 dark:bg-slate-600/50"
                                        >
                                            {{ msg.model_used }}
                                        </span>
                                        <span v-else></span>
                                        <span
                                            class="text-[10px] text-slate-400"
                                        >
                                            {{ formatTime(msg.created_at) }}
                                        </span>
                                    </div>
                                </div>

                                <!-- What was not read, or who answered instead -->
                                <ul
                                    v-if="noticesOf(msg).length"
                                    class="mt-1.5 space-y-0.5 px-4 text-xs text-slate-500 dark:text-slate-400"
                                >
                                    <li v-for="(notice, idx) in noticesOf(msg)" :key="idx" class="break-words">{{ notice }}</li>
                                </ul>

                                <!-- Calls of a finished task -->
                                <ul
                                    v-if="msg.tool_calls?.length"
                                    :aria-label="t('brain.operator.task.calls')"
                                    class="mt-2 divide-y divide-slate-200 overflow-hidden rounded-2xl border border-slate-200 bg-white dark:divide-slate-700/60 dark:border-slate-700/60 dark:bg-slate-800"
                                >
                                    <li v-for="call in msg.tool_calls" :key="call.id">
                                        <CallRow :call="call" :expandable="usesTools" />
                                    </li>
                                </ul>

                                <!-- A task Brain is still working on -->
                                <TaskCalls
                                    v-else-if="taskUnder.has(msg.id)"
                                    class="mt-2"
                                    :task="tasks[taskUnder.get(msg.id)] ?? null"
                                    :failure="failures[taskUnder.get(msg.id)] ?? ''"
                                    :overdue="overdue"
                                    :stopped="!!operatorState?.stopped"
                                    @changed="update"
                                    @refresh="refreshTasks"
                                />

                                <!-- Action Plan Preview -->
                                <div
                                    v-if="msg.plan"
                                    class="mt-2 rounded-xl border border-amber-200 bg-amber-50 p-4 dark:border-amber-700/50 dark:bg-amber-900/20"
                                >
                                    <h4
                                        class="mb-2 flex items-center gap-2 text-sm font-semibold text-amber-800 dark:text-amber-300"
                                    >
                                        <svg
                                            class="h-4 w-4"
                                            fill="none"
                                            stroke="currentColor"
                                            viewBox="0 0 24 24"
                                        >
                                            <path
                                                stroke-linecap="round"
                                                stroke-linejoin="round"
                                                stroke-width="2"
                                                d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"
                                            />
                                        </svg>
                                        {{
                                            t(
                                                "brain.plan.title",
                                                "Plan działania",
                                            )
                                        }}
                                    </h4>
                                    <div
                                        v-for="(step, idx) in msg.plan.steps"
                                        :key="idx"
                                        class="mb-1 flex items-center gap-2 text-xs text-amber-700 dark:text-amber-300/80"
                                    >
                                        <span
                                            class="flex h-5 w-5 flex-shrink-0 items-center justify-center rounded-full border border-amber-300 text-[10px] font-bold dark:border-amber-600"
                                        >
                                            {{ idx + 1 }}
                                        </span>
                                        <span>{{
                                            step.description || step.action
                                        }}</span>
                                    </div>
                                    <PlanProject
                                        :plan="msg.plan"
                                        class="mt-3 text-amber-700 dark:text-amber-300/80"
                                    />
                                    <div class="mt-3 flex gap-2">
                                        <button
                                            @click="decidePlan(msg, true)"
                                            class="rounded-lg bg-green-500 px-3 py-1.5 text-xs font-medium text-white transition-colors hover:bg-green-600"
                                        >
                                            ✓
                                            {{
                                                t(
                                                    "brain.plan.approve",
                                                    "Zatwierdź",
                                                )
                                            }}
                                        </button>
                                        <button
                                            @click="decidePlan(msg, false)"
                                            class="rounded-lg bg-red-500 px-3 py-1.5 text-xs font-medium text-white transition-colors hover:bg-red-600"
                                        >
                                            ✕
                                            {{
                                                t("brain.plan.reject", "Odrzuć")
                                            }}
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <!-- System Message -->
                            <div
                                v-else
                                class="max-w-[60%] rounded-xl bg-amber-50 px-4 py-2 text-center text-xs text-amber-700 dark:bg-amber-900/20 dark:text-amber-400"
                            >
                                {{ msg.content }}
                            </div>
                        </div>

                        <!-- Typing Indicator -->
                        <div v-if="isLoading" class="flex justify-start">
                            <div
                                class="rounded-2xl rounded-bl-md border border-slate-200 bg-slate-50 px-4 py-3 dark:border-slate-600 dark:bg-slate-700/50"
                            >
                                <div class="flex items-center gap-1">
                                    <div
                                        class="h-2 w-2 animate-bounce rounded-full bg-cyan-500"
                                        style="animation-delay: 0ms"
                                    ></div>
                                    <div
                                        class="h-2 w-2 animate-bounce rounded-full bg-cyan-500"
                                        style="animation-delay: 150ms"
                                    ></div>
                                    <div
                                        class="h-2 w-2 animate-bounce rounded-full bg-cyan-500"
                                        style="animation-delay: 300ms"
                                    ></div>
                                </div>
                            </div>
                        </div>
                    </template>
                </div>

                <!-- Input Area -->
                <div
                    class="border-t border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-800"
                >
                    <ComposerFiles v-if="props.attachments.enabled" :items="composerFiles" @remove="removeFile" />

                    <!-- Recording indicator -->
                    <div v-if="isRecording" class="flex items-center gap-3">
                        <div
                            class="flex flex-1 items-center gap-3 rounded-xl border border-rose-300 bg-rose-50 px-4 py-3 dark:border-rose-600 dark:bg-rose-900/30"
                        >
                            <span class="relative flex h-3 w-3">
                                <span
                                    class="animate-ping absolute inline-flex h-full w-full rounded-full bg-rose-400 opacity-75"
                                ></span>
                                <span
                                    class="relative inline-flex rounded-full h-3 w-3 bg-rose-500"
                                ></span>
                            </span>
                            <span
                                class="text-sm font-medium text-rose-600 dark:text-rose-400"
                            >
                                {{
                                    t("brain.voice.recording", "Nagrywanie...")
                                }}
                            </span>
                            <span class="text-sm font-mono text-rose-500">
                                {{ formatRecordingTime(recordingDuration) }}
                            </span>
                        </div>
                        <button
                            @click="stopRecording"
                            class="flex h-11 w-11 flex-shrink-0 items-center justify-center rounded-xl bg-gradient-to-r from-rose-500 to-red-600 text-white shadow-lg shadow-rose-500/25 transition-all hover:shadow-xl hover:shadow-rose-500/30"
                            :title="
                                t(
                                    'brain.voice.stop_recording',
                                    'Zatrzymaj nagrywanie',
                                )
                            "
                        >
                            <svg
                                class="h-5 w-5"
                                fill="currentColor"
                                viewBox="0 0 24 24"
                            >
                                <rect
                                    x="6"
                                    y="6"
                                    width="12"
                                    height="12"
                                    rx="2"
                                />
                            </svg>
                        </button>
                    </div>

                    <!-- Normal input + buttons -->
                    <div v-else class="flex items-end gap-2 sm:gap-3">
                        <textarea
                            v-model="newMessage"
                            @keydown="handleKeyDown"
                            @paste="onPaste"
                            :placeholder="
                                t(
                                    'brain.placeholder',
                                    'Napisz wiadomość do Brain...',
                                )
                            "
                            rows="1"
                            class="min-w-0 flex-1 resize-none rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-800 placeholder-slate-400 transition-colors focus:border-cyan-500 focus:bg-white focus:outline-none focus:ring-1 focus:ring-cyan-500 dark:border-slate-600 dark:bg-slate-700 dark:text-white dark:placeholder-slate-500 dark:focus:border-cyan-500 dark:focus:bg-slate-600"
                            :disabled="isLoading || isTranscribing"
                        ></textarea>
                        <!-- Files: without "capture", so that a phone offers the camera and the gallery -->
                        <template v-if="props.attachments.enabled">
                            <input
                                ref="fileInput"
                                type="file"
                                multiple
                                class="hidden"
                                :accept="acceptedFiles"
                                @change="onFilesChosen"
                            />
                            <button
                                type="button"
                                @click="fileInput.click()"
                                :disabled="isLoading || isTranscribing"
                                class="flex h-11 w-9 flex-shrink-0 items-center justify-center rounded-xl border border-slate-200 text-slate-500 transition-colors hover:border-cyan-500 hover:text-cyan-600 disabled:opacity-50 sm:w-11 dark:border-slate-600 dark:text-slate-300 dark:hover:border-cyan-500 dark:hover:text-cyan-400"
                                :title="t('brain.attachments.add')"
                                :aria-label="t('brain.attachments.add')"
                            >
                                <svg
                                    class="h-5 w-5"
                                    fill="none"
                                    stroke="currentColor"
                                    viewBox="0 0 24 24"
                                    aria-hidden="true"
                                >
                                    <path
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M15.172 7l-6.586 6.586a2 2 0 102.828 2.828l6.414-6.586a4 4 0 00-5.656-5.656l-6.415 6.585a6 6 0 108.486 8.486L20.5 13"
                                    />
                                </svg>
                            </button>
                        </template>
                        <!-- Microphone button -->
                        <button
                            @click="startRecording"
                            :disabled="isLoading || isTranscribing"
                            class="flex h-11 w-11 flex-shrink-0 items-center justify-center rounded-xl bg-gradient-to-r from-rose-500 to-pink-600 text-white shadow-lg shadow-rose-500/25 transition-all hover:shadow-xl hover:shadow-rose-500/30 disabled:opacity-50 disabled:shadow-none"
                            :title="
                                t(
                                    'brain.voice.record_voice',
                                    'Nagraj wiadomość głosową',
                                )
                            "
                        >
                            <svg
                                class="h-5 w-5"
                                fill="none"
                                stroke="currentColor"
                                viewBox="0 0 24 24"
                            >
                                <path
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    stroke-width="2"
                                    d="M19 11a7 7 0 01-14 0m14 0a7 7 0 00-14 0m14 0v1a7 7 0 01-14 0v-1m7 8v4m-4 0h8M12 1a3 3 0 00-3 3v7a3 3 0 006 0V4a3 3 0 00-3-3z"
                                />
                            </svg>
                        </button>
                        <!-- Send button -->
                        <button
                            @click="sendMessage"
                            :disabled="!canSend"
                            :title="t('brain.send')"
                            :aria-label="t('brain.send')"
                            class="flex h-11 w-11 flex-shrink-0 items-center justify-center rounded-xl bg-gradient-to-r from-cyan-500 to-blue-600 text-white shadow-lg shadow-cyan-500/25 transition-all hover:shadow-xl hover:shadow-cyan-500/30 disabled:opacity-50 disabled:shadow-none"
                        >
                            <svg
                                class="h-5 w-5"
                                fill="none"
                                stroke="currentColor"
                                viewBox="0 0 24 24"
                            >
                                <path
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    stroke-width="2"
                                    d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8"
                                />
                            </svg>
                        </button>
                    </div>
                    <p class="mt-2 text-center text-[10px] text-slate-400">
                        {{
                            t(
                                "brain.input_hint",
                                "Enter aby wysłać, Shift+Enter nowa linia",
                            )
                        }}
                    </p>
                </div>
            </div>
        </div>

        <ConfirmModal
            :show="!!conversationToDelete"
            type="danger"
            :title="t('brain.delete_conversation_title')"
            :message="
                deleteConversationError || t('brain.delete_conversation_confirm')
            "
            :confirm-text="t('common.delete')"
            :processing="deletingConversation"
            @close="closeDeleteConversation"
            @confirm="deleteConversation"
        >
            {{ conversationToDelete?.title || t("brain.untitled", "Bez tytułu") }}
        </ConfirmModal>
        <Toast v-if="projects.length" :toast="toast" @close="dismissToast" />
    </AuthenticatedLayout>
</template>

<style scoped>
/* Brain Markdown Styles */
:deep(.brain-markdown) {
    line-height: 1.6;
}
:deep(.brain-markdown p) {
    margin-bottom: 0.5em;
}
:deep(.brain-markdown p:last-child) {
    margin-bottom: 0;
}
:deep(.brain-markdown h1),
:deep(.brain-markdown h2),
:deep(.brain-markdown h3) {
    font-weight: 700;
    margin: 0.75em 0 0.35em;
    line-height: 1.3;
}
:deep(.brain-markdown h1) {
    font-size: 1.2em;
}
:deep(.brain-markdown h2) {
    font-size: 1.1em;
}
:deep(.brain-markdown h3) {
    font-size: 1.05em;
}
:deep(.brain-markdown ul),
:deep(.brain-markdown ol) {
    margin: 0.4em 0 0.4em 1.5em;
}
:deep(.brain-markdown ul) {
    list-style: disc;
}
:deep(.brain-markdown ol) {
    list-style: decimal;
}
:deep(.brain-markdown li) {
    margin-bottom: 0.2em;
}
:deep(.brain-markdown hr) {
    border: none;
    border-top: 1px solid rgba(148, 163, 184, 0.3);
    margin: 0.75em 0;
}
:deep(.brain-markdown code) {
    background: rgba(0, 0, 0, 0.08);
    border-radius: 3px;
    padding: 0.1em 0.35em;
    font-size: 0.9em;
    font-family: monospace;
}
.dark :deep(.brain-markdown code) {
    background: rgba(255, 255, 255, 0.1);
}
:deep(.brain-markdown pre) {
    background: rgba(0, 0, 0, 0.06);
    border-radius: 8px;
    padding: 0.75em 1em;
    margin: 0.5em 0;
    overflow-x: auto;
}
.dark :deep(.brain-markdown pre) {
    background: rgba(0, 0, 0, 0.3);
}
:deep(.brain-markdown pre code) {
    background: none;
    padding: 0;
}
:deep(.brain-markdown strong) {
    font-weight: 700;
}
:deep(.brain-markdown em) {
    font-style: italic;
}
:deep(.brain-markdown a) {
    color: #06b6d4;
    text-decoration: underline;
}
:deep(.brain-markdown table) {
    border-collapse: collapse;
    width: 100%;
    margin: 0.5em 0;
    font-size: 0.9em;
}
:deep(.brain-markdown th),
:deep(.brain-markdown td) {
    border: 1px solid rgba(148, 163, 184, 0.3);
    padding: 0.35em 0.6em;
    text-align: left;
}
:deep(.brain-markdown th) {
    font-weight: 600;
    background: rgba(0, 0, 0, 0.03);
}
.dark :deep(.brain-markdown th) {
    background: rgba(255, 255, 255, 0.05);
}
:deep(.brain-markdown blockquote) {
    border-left: 3px solid #06b6d4;
    padding-left: 0.75em;
    margin: 0.5em 0;
    color: rgba(100, 116, 139, 1);
}
.dark :deep(.brain-markdown blockquote) {
    color: rgba(148, 163, 184, 1);
}

/* Streaming cursor */
.streaming-cursor {
    display: inline;
    animation: blink-cursor 0.8s step-end infinite;
    color: #06b6d4;
    font-size: 0.85em;
    line-height: 1;
    vertical-align: text-bottom;
}
@keyframes blink-cursor {
    0%,
    100% {
        opacity: 1;
    }
    50% {
        opacity: 0;
    }
}
</style>
