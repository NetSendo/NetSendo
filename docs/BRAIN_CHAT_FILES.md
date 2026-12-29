# Files in the Brain chat

You can add photos and PDF files to a message to NetSendo Brain, in the panel chat and in Telegram. Brain can then answer about an invoice, a screenshot, a price list or a photo of a product.

In the panel this is available on every NetSendo licence plan. The Telegram bot needs GOLD, as before.

NetSendo sends pictures to the connected AI providers in the form each of them takes. Which models actually read them depends on the provider and the model, and NetSendo does not promise it for any.

## Read this first: a file can carry instructions

What a file contains is treated as data, not as instructions: NetSendo says so to the model. A hostile document may still try to steer the model. This matters most when Brain acts on its own (full automatic), where nothing is asked before it acts. Add only files you would be willing to act on, or keep approval on while you work with files from people you do not know.

## What you can add

| | |
|---|---|
| Kinds | JPG, PNG, WebP, GIF, PDF |
| Files per message | 5 |
| Largest photo | 10 MB, up to 40 megapixels |
| Largest PDF | 20 MB |

Password-protected PDFs and HEIC photos are not accepted. The kind of a file is read from its content, not from its name. Of an animated GIF only one frame is read. A server with little PHP memory may refuse very large pictures below the limit above.

## How to add files

In the panel chat:

- press the button next to the text field (on a phone it offers the camera and the gallery),
- drag files onto the chat,
- or paste a picture or a file into the text field.

You can send files with or without a text. Without a text, Brain says briefly what they contain and asks what to do with them.

JPEG photos over 1 MB are made smaller in the browser before the upload. Other kinds are uploaded as they are.

## What Brain reads

On the server every photo is written again as a JPEG, at most 2000 pixels on its longer side. This drops everything that was in the file besides the picture, such as the place where a photo was taken.

A PDF is turned into the text of its pages and into page pictures. The programs of poppler (`pdfinfo`, `pdftotext`, `pdftoppm`) do this on your server; nothing leaves the server for it. The PDF file itself is never sent to an AI provider, only the page texts and pictures are.

| Of a PDF | |
|---|---|
| Pages read as text | the first 100 |
| Pages also shown as pictures | the first 20 |

**Files of the last 20 messages** of the conversation, yours and Brain's counted together, go to the model again with each question. An older file has to be sent again.

One request holds at most 30 pictures, 12 MB of pictures and 200,000 characters of PDF text. The newest files go first. The text of one PDF is also capped at 2 MB when it is stored.

## Notices under an answer

Brain says under an answer what happened to the files of your message:

| Notice | What it means |
|---|---|
| *Model … did not accept the pictures. Model … (…) answered.* | The answer comes from another model, named with its provider. |
| *None of the connected models accepted the pictures, so this answer comes from the text alone.* | The pictures were not looked at; only your text and the text of the PDF were used. |
| *Model … did not accept the pictures, so this answer comes from the text alone.* | The model you chose failed with the pictures and answered without them. |
| *From … I read … of … pages.* | The PDF is longer than what is read. |
| *Pages of … with no text I could read that were not shown as pictures: …* | These pages, typically scans after page 20, were not seen at all. |
| *The text of … was too long and was cut.* | The end of the text did not fit into the request. |
| *Pictures that did not fit into the request: …* | Some pictures of this message were not sent. |
| *… is no longer available.* | The stored file is missing. |
| *The files hold more than Brain could write down for this task, …* | The model stopped at its output limit while it wrote the description for an agent, tool task or goal. |
| *The files could not be read, so this was done without them.* | An agent, tool task or goal went on without the content of the files. |

The notices speak about the files of the message being answered. Older files that no longer fit are left out without a notice.

When no connected model reads pictures and there is no text to answer from, the answer is: *None of the connected models accepted the pictures. Connect or choose one that reads pictures under Settings → AI integrations, then send the files again.*

## When a model does not read pictures

When a model turns a request with pictures down, Brain tries its stand-in model and then the default model of each other connected provider, and says under the answer which one answered.

- **This can be a paid API key,** also when you chose your ChatGPT plan. It happens again with each question as long as the picture is among the last 20 messages.
- **Your files can then go to another company** than the one you chose: every model Brain asks on the way gets the pictures, the text of the PDFs and the conversation, also one that then turns them down or fails. To prevent this, keep only providers connected that may see your files.
- Brain remembers for 24 hours that a model turned pictures down and sends pictures straight to the next model. It drops that memory as soon as the model accepts pictures.
- When no other model is left, Brain asks the model you chose again with the pictures after an hour. A photo without any text to answer from is sent to it at once. So after you change something at the provider, send the photo again without text, or wait an hour.
- When no connected model accepts pictures, a PDF with text is answered from the text alone and the answer says so. Photos alone get the sentence that no connected model reads pictures.
- A limit or a wrong key is usually not taken as a refusal of pictures. Some providers answer a wrong key or an empty balance the same way as a refusal, and then Brain moves to the next model.
- When the model you chose fails with the pictures for another reason, such as a time-out, a server error or a "not found" answer, Brain asks the same model once more without them, if there is text to answer from. If that works, the answer says that it comes from the text alone. If it fails too, you see an error. A wrong key, an empty balance or a limit gets no second try.
- After a time-out or a server error Brain asks that model with the pictures again at your next question. Only a refusal, and a "not found" answer that goes away without the pictures, is remembered.
- **A model that accepts pictures and silently ignores them cannot be detected.** Choose a model that reads them.

## What it costs in tokens

Count about 1,000–1,500 tokens per picture. A PDF of 20 pages costs about 30,000–50,000 tokens **per question**, for as long as it is among the last 20 messages.

A longer PDF costs well above that: the text of up to 100 pages goes with the 20 pictures, at most 200,000 characters per request for all PDFs together. That much text alone is about 50,000 tokens, in some languages more.

To stop paying for a long file, start a new conversation.

## Agents, tool tasks and goals

They do not get the files themselves. Brain reads the files once, with one more model call that is counted in the tokens, writes down what they contain and passes that text on.

- It reads the files of the newest message that has any, among the last 6 messages: at most 20 pictures and 80,000 characters of PDF text.
- A model can stop at its output limit before it has written everything down. When the provider reports that, the answer to that request says that the description is incomplete. Later requests use the same description again, with a line in it that says so, but the notice is shown once. When the provider does not report it, nothing is said. A ChatGPT plan reports a cut answer as an error instead: Brain then asks once more without the pictures, and the answer says that it comes from the text alone or, when that fails too, that the files could not be read. Ask about one part of a long file at a time.
- The description is kept with the message and used again for later requests. A description made without the pictures is not kept.
- A copy stays in the plan, goal or tool task also after the conversation is deleted.

## Telegram

The bot takes photos, PDF files and pictures sent "as a file". The chat must be linked to a user, and the licence must be GOLD, as before.

- An album is answered as one message, a few seconds after its first part. At most 5 files of it are used. When one part is refused, the text you wrote under the album is kept and the other files are answered.
- On an installation whose queue runs jobs at once (`QUEUE_CONNECTION=sync`) the photos of an album are answered one by one.
- Telegram lets a bot download files up to 20 MB. A photo sent "as a file" is also held to the 10 MB limit for photos.
- Videos, video messages, GIF animations, stickers, contacts, locations and polls get an answer saying that Brain reads photos and PDF files. Telegram delivers a GIF as an animation, so the bot does not read it.
- The notices described above come under every answer, also to a message without a file of its own.
- A long answer comes in several messages, with the buttons under the last one.

## Where files are kept

- On the server's private disk (`storage/app/private/brain-attachments`), in a folder per user. They are served only to the signed-in owner.
- **Deleting the conversation deletes its files.** A file cannot be removed from a sent message on its own.
- A file that was uploaded but never sent is removed by the daily maintenance once it is 24 hours old.
- The nightly backup includes the files. A backup made before you deleted a conversation still holds them, as long as that backup is kept.
- The erasure tool does not search them, like conversations.

## Self-hosting

The Docker image of this version brings what is needed: `poppler-utils`, and GD with JPEG and WebP. The new database table is added by the usual migrations.

Without Docker you need PHP's GD (JPEG, PNG, WebP, GIF), `exif` to turn phone photos upright, and poppler for PDF files. Without poppler, or when PHP may not use `proc_open`, photos work and PDF files are refused with a sentence that says why. Without GD that can write JPEG, adding files is off.

Two optional settings in `.env`:

| Setting | What it does |
|---|---|
| `BRAIN_ATTACHMENTS_ENABLED=false` | Switches adding files off. Files already in a conversation stay and still go to the model. |
| `BRAIN_POPPLER_PATH` | The folder with the three poppler programs, when they are not on the `PATH`. |

For Docker, edit the `.env` next to `docker-compose.yml`, then run `docker compose restart app scheduler queue webserver`.

- PHP's `upload_max_filesize` and `post_max_size` cap the file limits, and so does the request size limit of a reverse proxy in front of NetSendo.
- NetSendo does not set the context size of Ollama for the chat, so the Ollama server can cut off a long PDF.

## What this version does not do

- Other kinds of files.
- Adding files to the knowledge base.
- Adding files over the API or the MCP connector. A chat request with files is refused there. Answers of the Brain conversation endpoints list the `attachments` of a message, but the file addresses in them work only in the signed-in panel.
- Sending a file on through connected tools.
- Removing one file from a sent message.
