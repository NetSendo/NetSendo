# Brain tool connections

Connect NetSendo Brain to a [Model Context Protocol](https://modelcontextprotocol.io/) server of another program, see which tools it offers, decide what each one may do, try the reading ones by hand and ask Brain in the chat to use them (GOLD). The page is **Brain → Tools**, for the account owner only. NetSendo runs a tool when the owner presses *Try it* and when [Brain uses it](#brain-uses-the-tools) for a request of the owner.

## Switching it on

The feature is off by default. For Docker, add `BRAIN_TOOLS_ENABLED=true` to the `.env` next to `docker-compose.yml`, then run `docker compose restart app scheduler queue webserver` (`up -d` alone does not apply this setting).

Without Docker: set it in `.env`, run `php artisan config:cache` if you cache the configuration, and make sure Node.js is installed (NetSendo uses it to look up server names).

`BRAIN_TOOLS_ALLOW_PRIVATE_HOSTS=true` (default `false`) also allows servers on private addresses. Use it only for your own network. The server's name must be known to DNS, not only to `/etc/hosts`; otherwise enter its IP address. Over plain `http` such a server works only with an access token or without a login: signing in through the browser needs `https` on the tool server and on its sign-in server (except on localhost).

Without GOLD the owner can still open the page, stop all tools, pause a connection and disconnect. Switching `BRAIN_TOOLS_ENABLED` off hides everything but erases nothing, so disconnect first.

## Connecting a server

Press *Add connection*, enter the server address (usually called "MCP server URL") and press *Check*. What you see next depends on the server:

- **Sign-in (OAuth with PKCE).** Press *Connect* and choose on the server's page, in the same browser, what the connection may do. If that page gives you no choice, open *Ask for fewer permissions* before you connect and tick the ones you need: the server is then asked for these and no others. Where the server supports it, NetSendo registers itself as a client.
- **Your own client details.** If the server does not register clients, create an application there with the *Return address* shown in the dialog (`https://<your-domain>/brain/tools/oauth/callback`), then enter its client ID and, if given, its secret.
  - If the server's sign-in page says that the application is not registered although you entered no client details, the connection was made in version 2.16.0 or earlier with details a password manager had filled in. Remove the connection and add it again.
- **Access token.** For a server that offers no sign-in: create a token in that program and paste it.
- **No login.** Press *Connect*.

### Ready integrations

For these services there is no address to enter. *Brain → Tools* lists them under *Ready integrations*, and every one of them except Stripe also has a *Marketplace* page that says what its tool server offers. Press the *Connect* button of the service: NetSendo opens the service's own sign-in page in the same browser, you confirm the access there, and you come back to *Brain → Tools* with the tool list of the new connection open, every tool still off.

| Service | What it is |
| --- | --- |
| Aderlo Cloud | Hosting: mailboxes, domains and DNS, files, databases, backups |
| Telofia | AI phone assistant: calls and transcripts, outbound calls, SMS, contacts, appointments |
| Voxiora | AI phone assistant: calls and transcripts, outbound calls, SMS, contacts, appointments |
| GAPLI | Dropshipping: products from wholesalers, marketplace offers, orders, your online store |
| AI Agent HUB Social Media | Social media: posts, Reels and Stories on a calendar, comments, statistics |
| Higgsfield | AI images, animations and videos, as material for e-mails, campaigns, posts and reels |
| Stripe | Payments: customers, payments, invoices, subscriptions |

- NetSendo registers itself at the service and asks for every permission the service announces, so that its sign-in page can offer all of them. What the connection may do is decided on that page and, after it, by the level you give each tool.
- A sign-in you did not finish is continued with the same button (*Finish signing in*). A connection whose sign-in the service no longer accepts gets *Connect again*. Its name, tools and levels stay.
- A service is recognised by the host of its address, so a connection to one of them that was added by hand in an earlier version is shown as that service.
- If a service does not answer, the button says so and nothing is stored. If it does not let NetSendo register itself, add the server with *Add connection* and client details of your own.
- **Stripe** here is Brain's access to Stripe's own tool server. It is separate from *Settings → Stripe*, which connects payments, products and sales to NetSendo. On Stripe's page you choose the accounts or sandboxes and the permissions for each. Stripe ends such a sign-in after 14 days; the connection then asks to be connected again.
- **Higgsfield** and **AI Agent HUB Social Media** charge the credits of your account there for what they create or publish. Give such tools a level at which Brain asks you first (*Changes* or *Sends*), unless you want it to spend them on its own.

Telofia and Voxiora accept an outbound call or an SMS only when the request confirms that the person agreed to be contacted this way. Which tools you see depends on the permissions you grant when you connect.

## Levels

Press *Tools* on the connection to open the list. Every new tool is **Off**. NetSendo suggests a level from the server's hints and the tool's name; you choose and save. While the connection is connected, tools saved as *Reads* have a *Try it* link.

| Level | Meaning |
| --- | --- |
| Reads | Only looks up data. |
| Changes | Adds or changes data. |
| Sends | Sends something to other people. To save it, name the fields that hold the recipient, or mark that it uses no e-mail recipient. |
| Irreversible | Cannot be undone, for example deleting or buying. |

The level is your own statement: NetSendo cannot check what a tool really does, so read its description.

## Limits of connections

- Only `https` and public addresses (unless the second switch is on); no user name, password or `#` part in the address. A name that has only IPv6 addresses is refused. NetSendo connects to the address it has checked; behind an outbound proxy (`HTTPS_PROXY`) the proxy makes the connection.
- Enter the server's final address: NetSendo does not follow redirects when it connects or runs a tool.
- 200 tools per server, 40 switched-on tools per account. A tool whose definition is over 64 KB or whose name is over 191 characters is skipped.
- One tool call, or one reading of the tool list, may take 30 seconds (the list is tried twice if the server does not answer) and receive 2 MB. An answer is shown as text only, cut at 20,000 characters.

## What is stored

Access token, refresh token and client secret are encrypted in the database and never sent back to the browser. During a sign-in the client secret is also in the session, until the sign-in ends or the session expires. The server address (including any key in it), client ID, permissions and tool definitions are stored as they are. Each tool run is noted in Brain's activity log (connection, tool, whether it worked, duration), without the data sent or received. What Brain stores when it uses tools itself is described [below](#what-goes-to-the-ai-provider-and-what-is-kept).

## When something changes

NetSendo contacts a server only when you connect, refresh, try a tool or disconnect, and when Brain uses one of its tools. It looks for changes to the tools only on connecting and on *Refresh*. You get a message in the panel, and on Telegram if it is connected, after three failures in a row, when a new sign-in is needed and when a tool's definition has changed.

- **Three failures in a row:** the connection shows *not working*. A successful *Refresh* restores it.
- **Sign-in no longer accepted:** the connection *needs to be connected again*; press *Connect again*. If you ticked permissions when you added the connection, NetSendo asks for those again, as far as the server still offers them; otherwise you choose on the server's page as before. If it offers none of the ticked ones any more, or has changed its way of signing in, disconnect the server and add it again; if it now wants a token, the page asks for one. Expiring tokens are renewed automatically where the server allows it.
- **The server refuses a tool because a permission is missing:** only that tool fails, the others keep working. To grant more, disconnect the server and add it again.
- **A tool's definition changes:** it is marked *changed* and keeps its level, so check it; until you change the level, Brain can go on using it. A *Sends* tool whose chosen fields are gone is switched off.
- **A tool disappears:** no message is sent. After *Refresh*, a tool that had a level shows as *not available* and counts towards the 40 until you switch it off; one that was off is no longer listed.

## Disconnecting

*Disconnect* erases the tokens and client details and switches every tool off; the address and the tool list stay in the database. Then NetSendo asks the server to revoke the sign-in tokens, if the server offers that. You are not told when this fails, so to be sure remove NetSendo in the other program as well. A pasted token stays valid until you revoke it there.

## Brain uses the tools

You ask for something in the chat of NetSendo Brain. Brain picks the tools, fills in what they need, reads the answers and tells you what it did. By default it asks you before anything that is not reading.

### What it needs

- The GOLD plan and `BRAIN_TOOLS_ENABLED=true`.
- A connection that is *connected* and not paused, with at least one tool that is not **Off**.
- An AI model that can call tools. NetSendo can use tools with OpenAI, Anthropic, Google Gemini, Grok, OpenRouter, Ollama and a [ChatGPT plan](CHATGPT_PLAN.md); not every model of these providers can. In the Brain settings you can choose a model for *Work with Tools*.
- A running queue worker and scheduler. The standard Docker set-up has both.

Only the account owner can do this, and only in the chat in the panel (typed or spoken). Requests through an API key, the MCP connector or Telegram do not start it, and neither do team members.

### Asking in the chat

Write what you want, for example "Look in the mailbox for a message from Anna and draft a reply". Brain decides from your message whether it needs the tools; naming the program helps. Some phrases that ask for an analysis of your situation still start that analysis. Brain's own agents (campaigns, lists, CRM and so on) cannot use the connected tools.

Under the answer you see which tools were used. A task that takes longer than about 45 seconds goes on in the background, and the answer appears in the same conversation. *Stop this task* ends one task; calls already made are not undone. A message that is only a stop word ("stop", "cancel" or "abort", or the same in Polish, German or Spanish), sent as a reply to such an answer, does the same.

Brain also has five built-in look-ups: find a person, read a person's card, read the one-to-one mail threads with a person, search the knowledge base and list your offers. They only read, they see your account's contacts, and they run without asking.

### With approval or full automatic

Choose it on **Brain → Tools**, under *How Brain uses the tools*. The work mode of Brain (advisory, semi-automatic, autonomous) does not change this setting. Switching to *With approval* applies at once, also to a task that is already running. A task started *With approval* keeps asking until it ends, whatever you switch later. A task started in *Full automatic* asks while the mode is *With approval* and stops asking when you switch back. The header of the chat shows *Tools: asks first* or *Tools: full automatic*.

| Level of the tool | *With approval* (default) | *Full automatic* |
| --- | --- | --- |
| Reads | runs at once | runs at once |
| Changes | asks you | runs at once |
| Sends | asks you | runs at once |
| Irreversible | asks you | runs at once |

**With approval:** a card in the chat shows the tool, the connection and everything Brain would pass on. Press *Approve*, *Reject* or *Reject with a note*. A call is approved only with the button: a "yes" typed in the chat approves nothing. A stop word ends the task and with it rejects the calls that wait. A request waits 24 hours, then it expires and the call is not made. Requests waiting in other conversations are shown above the messages, and all of them in the Monitor. An approved call is checked against the rules and limits again before it is made.

**Full automatic** asks about nothing: Brain sends, changes and deletes within the limits. You switch it on only in the window *Switch on full automatic?*. When you switch back to *With approval*, a running task asks you before its next call that is not *Reads*. **Simulation mode (dry-run)** in the Brain settings also applies at once: from then on a running task only reads, and a request that is already waiting is not carried out when you approve it, only marked as a simulation. A task started in simulation mode stays a simulation when you switch the mode off; a task started without it carries out its next calls again.

In both modes a **Reads** tool runs without asking, so what Brain passes to it reaches that server without your approval. Text from outside, for example an e-mail or a web page, can steer what Brain does. Set levels with care and connect only servers you trust.

Some servers ask for a confirmation inside the call, for example that a person agreed to be called. Brain fills that in like any other field. NetSendo does not check consent for calls or text messages.

### Limits of a task and of a day

Change them with the *Limits* button. Zero means that Brain never does that thing (the token limit is at least 10,000).

| Limit | Default |
| --- | --- |
| Steps (questions to the AI model) in one task | 15 |
| Uses of tools in one task, built-in look-ups included | 30 |
| Minutes of work in one task (waiting for you does not count) | 10 |
| Tokens in one task | 300,000 |
| Tasks per day | 300 |
| Uses of sending tools per day (level *Sends*) | 30 |
| Uses of changing tools per day (level *Changes*) | 200 |
| Uses of irreversible tools per day (level *Irreversible*) | 10 |
| Recipients in one message (e-mail addresses that are checked, see below) | 5 |

The daily limits are for the whole account and start again at midnight, server time. A send is counted per use of the tool: one message to five people counts once.

The **token limit** is what bounds the cost of one task at your AI provider. Brain looks at it before each question to the model. Once it is reached, it asks only for a short summary, so the real total can be somewhat higher. A provider that does not report token use never reaches this limit; the limits of steps and uses of tools still bound the task. The short request that decides whether your message needs the tools is not counted. `BRAIN_OPERATOR_TASK_TOKENS` changes the default of the installation. With Ollama, `BRAIN_OPERATOR_OLLAMA_NUM_CTX` (default 16384) sets how long a conversation the model is asked to hold; long tasks may need more memory on the Ollama server.

### Stopping and trying out

- **Stop all tools** works with one click: Brain starts no new call to a connected tool, and a running task is ended at its next step. A request that is waiting cannot be carried out while the tools are stopped; after *Allow again* it can be approved until it expires. To end it for good, reject it or stop its task. A call already on its way is not recalled.
- **Pause** at a connection stops Brain from using that one connection, until you press *Resume*. The levels stay as they are.
- **Simulation mode (dry-run)** in the Brain settings: tools that read still run and nothing else is done, also in a task that is already running. The journal shows *Simulation, not done* (see [above](#with-approval-or-full-automatic)).

### What is checked before a send

This applies to tools with the level **Sends**, unless the tool is marked *No e-mail recipient*. NetSendo reads every address in the recipient fields you named, and in fields called `to`, `cc` and `bcc`. A call is refused when:

- the person is marked **Do not write**;
- the contact's own status is not active (for example bounced, unsubscribed or inactive), or the contact or its CRM card was deleted;
- the address is on the suppression list;
- a recipient field cannot be read as plain e-mail addresses, or there are more recipients than the limit allows.

**Unsubscribing from a list does not block a send.** This includes the unsubscribe link in your messages: it changes the person's list membership, not the contact's own status. Set *Do not write* for a person Brain must not write to, or add the address to the suppression list.

An address that is not among your contacts passes and is marked in the journal, unless it is on the suppression list. Addresses written inside the text of a message are not checked. A tool that sends something but is saved as *Changes* or *Irreversible* is not checked either.

### The journal

**Brain → Monitor → Tool calls** lists what Brain did with the tools: the tool, what was decided and the content. You can filter by connection and decision. The tab needs GOLD. It stays when the tools are stopped or no tool is switched on.

NetSendo repeats only a *Reads* call by itself, once, when a server does not answer. If a send or a change gets no usable answer, its outcome may be unknown: check in the other program before you ask again.

### What goes to the AI provider and what is kept

Your request, the last few messages of the conversation, the names and descriptions of the switched-on tools, what Brain passes to the tools and what they answer (contact data and mail text included) go to the AI provider chosen for this work in the Brain settings. The request that decides whether your message needs the tools goes to the provider of the model chosen for *Orchestration*, with the recent messages and the names of the connections. Brain's final answer also goes to the provider of the conversation model, which writes the title of a new conversation, and later messages in that conversation carry it to whichever model handles them. Connection tokens are not sent; NetSendo removes them from an answer that repeats them.

NetSendo keeps the content of a task for **30 days** and the record of what was called, when and who decided for **12 months**. The request, what was passed on, the tool answers and the exchange with the model are stored encrypted. Brain's final answer and your rejection notes are not encrypted, but are removed after the same 30 days. Erasing a person empties the stored task content in which their e-mail address appears, and stops such a task. Your messages and Brain's answers stay in the conversation: the 30 days do not remove them, and erasing a person does not remove conversations with Brain (as for every Brain conversation).

### Limits of this version

- Tools that reach a person without an e-mail address (a phone call, a text message) are not checked against the *Do not write* mark, bounces or the suppression list. Keep them on a level that asks you and use *With approval*, or leave them **Off**, if that matters to you.
- A send whose data names no recipient at all (for example only the message it replies to) is not checked for recipients.
- Unsubscribing from a list does not block a send by a connected tool (see above).
- Content that names a person only by name or phone number is not found by an erasure and stays until the 30 days are over.
- The built-in look-ups only read, and see your account's contacts.
- Daily limits are counted when a call is made, so tasks working at the same moment can go slightly over.
- One unfinished task per conversation: while a task is running or a call waits for your decision, new requests for the tools in that conversation are not started; ask again once the task is finished. (Two messages sent at the very same moment can still start two tasks.)
- A task that waits more than 30 minutes for a free queue worker is ended; you can ask again.
- Models that offer tool calling only through a newer interface than the one NetSendo uses answer with an error. Choose another model for *Work with Tools*.
- Not in this version: Brain using the tools in the background on its own and watching for events, approvals through Telegram, sending NetSendo's own one-to-one mail as a tool, saving what was sent into CRM threads.
