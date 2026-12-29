<?php

namespace App\Http\Controllers;

use App\Models\BrainAttachment;
use App\Services\Brain\Attachments\AttachmentRejected;
use App\Services\Brain\Attachments\AttachmentStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * The files of the Brain chat over HTTP. Every one belongs to one user, to anybody else it
 * does not exist.
 */
class BrainAttachmentController extends Controller
{
    /** The policy nginx gives uploaded files (docker/nginx/default.conf), these do not pass it */
    private const PHOTO_POLICY = "default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; media-src 'self'; font-src data:; sandbox";

    public function __construct(private AttachmentStore $store) {}

    /** POST /brain/api/attachments */
    public function store(Request $request): JsonResponse
    {
        try {
            $file = $this->uploaded($request);
            $attachment = $this->store->store($request->user(), $file->getRealPath(), $file->getClientOriginalName(), 'web');
        } catch (AttachmentRejected $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 422);
        }

        return response()->json($attachment->forPanel(), 201);
    }

    /** DELETE /brain/api/attachments/{id}. A sent file goes only with its conversation */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->store->delete(BrainAttachment::forUser($request->user()->id)->unsent()->findOrFail($id));

        return response()->json(['success' => true]);
    }

    /** GET /brain/attachments/{id}/file */
    public function file(Request $request, int $id): BinaryFileResponse
    {
        $attachment = BrainAttachment::forUser($request->user()->id)->findOrFail($id);

        return $this->serve($request, $attachment, $attachment->mainFile(), $attachment->isPdf() ? 'application/pdf' : 'image/jpeg');
    }

    /** GET /brain/attachments/{id}/thumb */
    public function thumb(Request $request, int $id): BinaryFileResponse
    {
        $attachment = BrainAttachment::forUser($request->user()->id)->findOrFail($id);
        abort_unless($attachment->isImage(), 404);

        return $this->serve($request, $attachment, 'thumb.jpg', 'image/jpeg');
    }

    /**
     * PHP refuses some uploads before there is anything to validate, and the answer must
     * still say why in the same shape.
     *
     * @throws AttachmentRejected
     */
    private function uploaded(Request $request): UploadedFile
    {
        $file = $request->file('file');

        if ($file instanceof UploadedFile && $file->isValid()) {
            return $file;
        }

        $error = $file instanceof UploadedFile ? $file->getError() : null;

        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            // Nothing arrived, so the kind of the file is unknown and the larger limit is named
            $limits = $this->store->limits();
            $bytes = max($limits['max_image_bytes'], $limits['max_pdf_bytes']);

            throw new AttachmentRejected('too_large', ['limit' => round($bytes / 1048576, 1)]);
        }

        throw new AttachmentRejected('corrupt');
    }

    private function serve(Request $request, BrainAttachment $attachment, string $file, string $type): BinaryFileResponse
    {
        $path = $attachment->absolutePath($file);
        abort_unless(is_file($path), 404);

        $headers = [
            'Content-Type' => $type,
            'Content-Disposition' => $this->disposition($attachment),
            'X-Content-Type-Options' => 'nosniff',
            // The browser asks each time: the next one signed in there may be somebody else, and a
            // deleted file must be gone
            'Cache-Control' => 'no-cache',
        ];

        // The PDF viewer of a browser does not work under the policy
        if ($attachment->isImage()) {
            $headers['Content-Security-Policy'] = self::PHOTO_POLICY;
        }

        // A file response is public unless told otherwise
        $response = response()->file($path, $headers)->setPrivate();
        // From the state of the file, because a PDF of many megabytes would be read for a hash
        $response->setEtag(sha1(implode('|', [$attachment->directory, $file, filesize($path), filemtime($path)])));
        $response->isNotModified($request);

        return $response;
    }

    private function disposition(BrainAttachment $attachment): string
    {
        // What is served is not what was sent: a photo is always a JPEG
        $stem = (string) preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $attachment->original_name);
        $stem = $stem === '' ? 'file' : $stem;
        $extension = $attachment->isPdf() ? '.pdf' : '.jpg';
        // The plain form must be printable ASCII without "%" and slashes, and some scripts leave nothing
        $plain = trim((string) preg_replace('~[^\x20-\x7E]|[%/\\\\]~', '', Str::ascii($stem)));

        return HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_INLINE,
            $stem.$extension,
            ($plain === '' ? 'file' : $plain).$extension,
        );
    }
}
