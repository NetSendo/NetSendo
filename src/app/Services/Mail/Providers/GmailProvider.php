<?php

namespace App\Services\Mail\Providers;

use App\Services\Erasure\AddressMatcher;
use App\Helpers\EmailHtmlDocument;
use App\Helpers\EmailPlainText;
use App\Services\Mail\MailProviderInterface;
use App\Services\Mail\Providers\Concerns\AppliesCustomHeaders;
use App\Services\Mail\GmailOAuthService;
use App\Models\Mailbox;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Address;
use Illuminate\Support\Facades\Http;
use Exception;
use Log;

class GmailProvider implements MailProviderInterface
{
    use AppliesCustomHeaders;

    private const GMAIL_API_URL = 'https://gmail.googleapis.com/gmail/v1/users/me/messages/send';

    public function __construct(
        private GmailOAuthService $oauthService,
        private Mailbox $mailbox,
        private string $fromEmail,
        private string $fromName
    ) {}

    public function send(string $to, string $toName, string $subject, string $htmlContent, array $headers = [], array $attachments = [], ?string $textContent = null, ?bool $trackingEnabled = null): bool
    {
        // Ensure a valid HTML document structure (issue #22 — HTML_MIME_NO_HTML_TAG).
        $htmlContent = EmailHtmlDocument::wrap($htmlContent, $subject);
        $textContent = EmailPlainText::forEmail($textContent, $htmlContent);

        try {
            // Get valid access token
            $accessToken = $this->oauthService->getValidAccessToken($this->mailbox);

            // Create MIME message using Symfony Mailer component
            $email = (new Email())
                ->from(new Address($this->fromEmail, $this->fromName))
                ->to(new Address($to, $toName))
                ->subject($subject)
                ->html($htmlContent);

            if ($textContent !== null) {
                $email->text($textContent);
            }

            // Return-Path is a path header: added as text, Symfony throws
            if (!empty($headers['Return-Path'])) {
                $email->returnPath($headers['Return-Path']);
            }
            unset($headers['Return-Path']);

            // Add custom headers
            $this->applyCustomHeaders($email, $headers);

            // Add attachments
            foreach ($attachments as $attachment) {
                if (isset($attachment['path']) && file_exists($attachment['path'])) {
                    $email->attachFromPath(
                        $attachment['path'],
                        $attachment['name'] ?? basename($attachment['path']),
                        $attachment['mime_type'] ?? 'application/pdf'
                    );
                }
            }

            // Get raw content headers + body
            $rawMessage = $email->toString();

            // Base64URL encode the message
            $encodedMessage = $this->base64UrlEncode($rawMessage);

            // Send via Gmail API
            $response = Http::withToken($accessToken)
                ->post(self::GMAIL_API_URL, [
                    'raw' => $encodedMessage
                ]);

            if (!$response->successful()) {
                Log::error('Gmail API send failed', [
                    'status' => $response->status(),
                    'body' => AddressMatcher::hideAddress($response->body(), $to),
                ]);
                throw new Exception('Gmail API Error: ' . $response->json('error.message', 'Unknown error'));
            }

            return true;
        } catch (Exception $e) {
            Log::error("GmailProvider send failed: " . AddressMatcher::withoutAddress($e, $to));
            throw $e;
        }
    }

    public function testConnection(?string $toEmail = null): array
    {
        try {
            // Test if we can get a valid token
            $accessToken = $this->oauthService->getValidAccessToken($this->mailbox);

            // Check profile to verify scope
            // Check profile to verify scope - use UserInfo (OIDC) instead of Gmail API to avoid extra scopes
            $profile = $this->oauthService->getUserInfo($accessToken);
            $emailAddress = $profile['email'];

            // If test recipient is provided, try to send an email
            if ($toEmail) {
                $subject = "Test Connection for {$this->mailbox->name}";
                $body = "<h1>Connection Successful!</h1><p>This email confirms that your Gmail mailbox '{$this->mailbox->name}' is correctly connected and able to send emails.</p>";

                $this->send($toEmail, 'Test Recipient', $subject, $body);

                return [
                    'success' => true,
                    'message' => "Connected successfully as {$emailAddress} and test email sent to {$toEmail}",
                ];
            }

            return [
                'success' => true,
                'message' => "Connected successfully to Gmail API as {$emailAddress}",
            ];
        } catch (Exception $e) {
            return [
                'success' => false,
                'message' => 'Connection failed: ' . $e->getMessage(),
            ];
        }
    }

    public function getProviderName(): string
    {
        return 'Gmail';
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
