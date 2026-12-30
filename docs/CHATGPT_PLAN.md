# ChatGPT plan (experimental)

Brain and the AI assistants can work on your ChatGPT plan instead of an API key. You connect the plan by signing in to ChatGPT with a one-time code.

This is experimental. The ChatGPT terms of use bind you as the owner of the account, and the provider may limit or switch off this access at any time. Keep an API-key provider connected if AI work must not stop.

It is available on every NetSendo licence plan.

## Who can connect it

Only the installation's administrator (the account owner, not an invited team member) can connect the plan, sign in again, test it, change it or disconnect it. There is one ChatGPT plan per installation.

## Connecting

1. Open **Settings → AI Integrations** and press **Connect** in the row **ChatGPT**.
2. A window shows a one-time code, valid for up to 15 minutes, and a button that opens the OpenAI sign-in page.
3. Sign in to ChatGPT on that page and type the code there.
4. The window notices by itself and the row shows **Connected**.

## What uses the plan

While it works, the plan is the first choice for AI text work in the installation:

- Brain's chat, with the answer written live;
- Brain's work with [connected tools](BRAIN_TOOL_CONNECTIONS.md), which still needs what that guide lists;
- the other AI features that generate text with the default provider.

[Files added to the Brain chat](BRAIN_CHAT_FILES.md) go through the plan like any text request. Reading pictures through a ChatGPT plan has not been tried on a live plan yet. If the plan's model turns pictures down, Brain uses another connected provider and says so under the answer; that can be a paid API key.

The first connection moves Brain to the plan for everybody in the installation, team members included: the Brain model, and the models assigned to kinds of tasks under **Brain → Settings → Advanced model settings**, are reset so that every task uses the plan. All requests then go to the same ChatGPT account and count against its limits. After that, anybody can choose another Brain model or assign another provider to a kind of task, and that choice is kept. Signing in again changes nothing in Brain's settings.

The AI assistants in the message, subject, SMS and template editors let you pick a provider. While the plan works it is preselected there. A provider you chose in the settings of a particular feature also stays.

The models offered are those of your ChatGPT account; until the account's list has been read, NetSendo offers a built-in one. **Test connection** in the menu of the row reads the list again. If the row's default model is no longer on it, another one takes its place and the test says so. Choose one with **Edit** in the row, or in Brain's settings. When Brain or an assistant asks for a model the plan does not know, the row's default model is used. The plan takes no limit on the length of an answer and no creativity setting.

## What stays on an API key

The plan does not do these; they need their own provider, as before:

| What | Needs |
|---|---|
| Semantic search of Brain's knowledge base (GOLD) | an API-key provider that offers it, or a local Ollama (GOLD) |
| Transcribing voice messages | an OpenAI API key |
| Scanning business cards with the card scanner | an OpenAI or Google Gemini API key |

## Limits and expired sign-in

Work done by Brain and the assistants counts against the same usage limits as your own conversations in ChatGPT.

When the limit of the plan is reached, or the sign-in is no longer valid, the plan rests:

- **With another AI provider connected,** that provider answers at once, the request that ran into the limit included, and does the AI work until the plan works again. Only an answer that was already being written stops where it is; ask again.
- **With no other provider connected,** Brain and the assistants answer with a sentence saying what is wrong with the plan and, for a limit, usually when the plan will be tried again.
- **A running task with connected tools** ends and says the same sentence. It does not move to another provider; what it has already done stays done. Ask again to start a new task.
- The administrator who connected the plan gets one notification in the panel, and another when the plan works again by itself. If that account no longer exists, every administrator gets it.

**A provider with an API key is paid by use, and it takes over without asking. If you do not want that, keep no API key connected.** Voice, card scanning and search, listed above, then have no key to work with.

After a limit the plan comes back by itself, at the time the provider gives (when it gives none, NetSendo tries again after 15 minutes). After an expired sign-in, open the menu of the row and press **Sign in again**.

The plan also rests in two other cases, each with its own notification:

- **The ChatGPT account does not include this access.** Sign in again with an account that has it, or disconnect the plan.
- **OpenAI does not accept connections from your server.** NetSendo tries again every 15 minutes, when there is AI work to do. If it stays that way, disconnect the plan and connect a provider with an API key.

NetSendo shows a cost of 0 for work done on the plan. Usage is recorded under the model name followed by "(ChatGPT plan)".

## Privacy

What Brain and the assistants send goes to your ChatGPT account and follows that account's settings. On personal ChatGPT plans, conversations may be used to improve the provider's models until you switch that off in the ChatGPT settings (**Data controls**).

## Disconnecting

**Disconnect**, in the menu of the row, removes the connection from NetSendo and signs NetSendo out at the provider. You are not told when that sign-out fails. Brain moves to another connected AI provider; without one it stops answering.

The switch in the row only stops NetSendo from using the plan; you stay signed in.

## Switching the feature off

The owner of the server can set `AI_CHATGPT_PLAN_ENABLED=false` in `.env`. It hides the provider, leaves an existing connection unused and stops all requests to it. The stored connection stays and works again when you turn the setting back on.

For Docker, edit the `.env` next to `docker-compose.yml`, then run `docker compose restart app scheduler queue webserver` (`up -d` alone does not apply this setting). Without Docker, run `php artisan config:cache` if you cache the configuration, and then `php artisan queue:restart`, so that a running queue worker notices the change.

## Troubleshooting

- **The sign-in page refuses the code.** Switch on sign-in with a code in the security settings of your ChatGPT account, then ask for a new code.
- **The code has expired.** It is valid for up to 15 minutes. Press **Issue a new code**.
- **The row shows "Sign in again".** The sign-in is no longer valid. Use **Sign in again** in the menu of the row.
- **The row shows "Plan limit reached" or "Plan limit until …".** Wait; the plan comes back by itself.
- **The row shows "This account has no access".** The connected ChatGPT account cannot be used this way. Use **Sign in again** with another account, or disconnect the plan.
- **The row shows "OpenAI does not accept this server".** NetSendo tries again from time to time. If nothing changes, connect a provider with an API key.
- **A model is missing or no longer works.** Use **Test connection** in the menu of the row; it reads your account's models again.
