import { computed, onScopeDispose, reactive, ref } from "vue";
import { useI18n } from "vue-i18n";
import axios from "axios";
import { compressImage } from "@/Composables/useImageCompression";

const PHOTO_TYPES = ["image/jpeg", "image/png", "image/webp", "image/gif"];
const PDF_TYPE = "application/pdf";
const MB = 1024 * 1024;

/**
 * The files of the message being written. Each one is uploaded as soon as it is added, and only
 * its id goes out with the message.
 *
 * @param {{enabled: boolean, pdf: boolean, max_files: number, max_image_bytes: number, max_pdf_bytes: number}} limits
 */
export function useAttachments(limits) {
    const { t } = useI18n();
    // { key, name, kind, status: 'uploading' | 'ready' | 'error', progress, error, id, thumbUrl, pages, file }
    const items = ref([]);
    const uploads = new Map();
    let lastKey = 0;

    const types = limits.pdf ? [...PHOTO_TYPES, PDF_TYPE] : PHOTO_TYPES;
    const accept = types.join(",");

    const ready = computed(() => items.value.filter((item) => item.status === "ready"));
    const readyIds = computed(() => ready.value.map((item) => item.id));
    // As the server describes them, in the order it keeps them
    const readyFiles = computed(() => ready.value.map((item) => item.file).sort((a, b) => a.id - b.id));
    const hasReady = computed(() => ready.value.length > 0);
    const isUploading = computed(() => items.value.some((item) => item.status === "uploading"));

    const maxBytes = (kind) => (kind === "pdf" ? limits.max_pdf_bytes : limits.max_image_bytes);
    const tooLarge = (kind) =>
        t("brain.attachments.error_too_large", { limit: Math.round((maxBytes(kind) / MB) * 10) / 10 });

    const unsupported = (type) => {
        if (limits.pdf) return t("brain.attachments.error_unsupported");
        return type === PDF_TYPE
            ? t("brain.attachments.error_pdf_unavailable")
            : t("brain.attachments.error_unsupported_no_pdf");
    };

    const isListed = (item) => items.value.some(({ key }) => key === item.key);

    const fail = (item, error) => {
        item.status = "error";
        item.error = error;
    };

    // One that stays on the server is removed there after a day
    const deleteOnServer = (id) => axios.delete(`/brain/api/attachments/${id}`).catch(() => {});

    /**
     * Large JPEG photos are made smaller first. The other kinds can be transparent, which a JPEG
     * made here would turn black; the server paints it white. What cannot be opened here is left
     * to the server to judge.
     */
    const prepared = async (file) => {
        if (file.type !== "image/jpeg") return file;

        const limitKB = limits.max_image_bytes / 1024;
        try {
            const result = await compressImage(file, { maxSizeKB: Math.min(1024, limitKB), targetSizeKB: limitKB });
            return result.file;
        } catch (error) {
            return file;
        }
    };

    const refusal = (error, kind) => {
        const status = error.response?.status;
        if (status === 422 && error.response.data?.message) return error.response.data.message;
        // The web server or PHP turned the whole request down, without a message of ours
        if (status === 413) return tooLarge(kind);
        return t("brain.attachments.error_failed");
    };

    const upload = async (item, original) => {
        const file = await prepared(original);
        if (!isListed(item)) return;
        if (file.size > maxBytes(item.kind)) return fail(item, tooLarge(item.kind));

        const form = new FormData();
        form.append("file", file, file.name);
        const controller = new AbortController();
        uploads.set(item.key, controller);

        try {
            const { data } = await axios.post("/brain/api/attachments", form, {
                signal: controller.signal,
                onUploadProgress: ({ loaded, total }) => {
                    if (total) item.progress = Math.round((loaded / total) * 100);
                },
            });

            // Removed while the server was answering
            if (!isListed(item)) return deleteOnServer(data.id);

            Object.assign(item, {
                status: "ready",
                id: data.id,
                name: data.name,
                thumbUrl: data.thumb_url,
                pages: data.pages,
                file: data,
            });
        } catch (error) {
            fail(item, refusal(error, item.kind));
        } finally {
            uploads.delete(item.key);
        }
    };

    const add = (fileList) => {
        if (!limits.enabled) return;

        for (const file of Array.from(fileList ?? [])) {
            const item = reactive({
                key: ++lastKey,
                name: file.name,
                kind: file.type === PDF_TYPE ? "pdf" : "image",
                status: "uploading",
                progress: 0,
                error: "",
                id: null,
                thumbUrl: null,
                pages: null,
                file: null,
            });
            const taken = items.value.filter(({ status }) => status !== "error").length;
            items.value.push(item);

            if (!types.includes(file.type)) {
                fail(item, unsupported(file.type));
            } else if (taken >= limits.max_files) {
                fail(item, t("brain.attachments.error_too_many", { max: limits.max_files }));
            } else {
                upload(item, file);
            }
        }
    };

    /** Once all of it is sent the server keeps the file anyway, so its answer is awaited for the id. */
    const stopUpload = (item) => {
        if (item.progress < 100) uploads.get(item.key)?.abort();
    };

    const remove = (key) => {
        const item = items.value.find((one) => one.key === key);
        if (!item) return;

        items.value = items.value.filter((one) => one.key !== key);
        if (item.status === "uploading") stopUpload(item);
        else if (item.id) deleteOnServer(item.id);
    };

    /** For a message that was sent: its files stay on the server. */
    const clear = () => {
        items.value = [];
    };

    onScopeDispose(() => {
        const left = items.value;
        clear();
        left.forEach(stopUpload);
    });

    return { items, accept, add, remove, clear, readyIds, readyFiles, isUploading, hasReady };
}
