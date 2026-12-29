# ChatGPT plan (experimental)

Brain and the AI assistants can work on your ChatGPT plan instead of an API key. You connect the plan by signing in to ChatGPT with a one-time code.

This is experimental. The ChatGPT terms of use bind you as the owner of the account, and the provider may limit or switch off this access at any time. Keep an API-key provider connected if AI work must not stop.

It is available on every NetSendo licence plan.

## Who can connect it

Only the installation's administrator (the account owner, not an invited team member) can connect the plan, sign in again, change it or disconnect it. There is one ChatGPT plan per installation.

## Connecting

1. Open **Settings → AI Integrations** and press **Connect** in the row **ChatGPT**.
2. A window shows a one-time code, valid for 15 minutes, and a button that opens the OpenAI sign-in page.
3. Sign in to ChatGPT on that page and type the code there.
4. The window notices by itself and the row shows **Connected**.

## What uses the plan

While it works, the plan is the first choice for AI text work in the installation:

- Brain's chat, with the answer written live;
- Brain's work with [connected tools](BRAIN_TOOL_CONNECTIONS.md), which still needs what that guide lists;
- the other AI features that generate text with the default provider.

It becomes Brain's model for the administrator who connected it. Users who had explicitly chosen another AI integration as their Brain model keep their choice. Everyone else, team members included, works on the plan: their requests go to the same ChatGPT account and count against its limits.

The AI assistants in the message, subject, SMS and template editors let you pick a provider. The plan is one of the choices there; select **ChatGPT** if another provider is preselected. A provider you chose in the settings of a particular feature also stays.

The models offered come from your ChatGPT account. Choose one with **Edit** in the row, or in Brain's settings. When Brain or an assistant asks for a model the plan does not know, the row's default model is used. The plan takes no limit on the length of an answer and no creativity setting.

## What stays on an API key

The plan does not do these; they need their own provider, as before:

| What | Needs |
|---|---|
| Semantic search of Brain's knowledge base | an API-key provider that offers it, or a local Ollama |
| Transcribing voice messages | an OpenAI API key |
| Reading images, such as scanned business cards | an OpenAI or Google Gemini API key |

## Limits and expired sign-in

Work done by Brain and the assistants counts against the same usage limits as your own conversations in ChatGPT.

When the limit of the plan is reached, or the sign-in is no longer valid:

- the message that runs into it is answered with a sentence saying what is wrong with the plan;
- the administrator who connected the plan gets one notification in the panel;
- later AI work moves to the next connected AI provider until the plan works again. With no other provider connected, Brain answers that no AI provider is configured.

**A provider with an API key is paid by use. If you do not want a paid provider to take over, keep no API key connected.** Voice, image reading and search, listed above, then have no key to work with.

After a limit the plan comes back by itself, at the time the provider gives (when it gives none, NetSendo tries again after 15 minutes). After an expired sign-in, open the menu of the row and press **Sign in again**.

NetSendo shows a cost of 0 for work done on the plan. Usage is recorded under the model name followed by "(ChatGPT plan)".

## Privacy

What Brain and the assistants send goes to your ChatGPT account and follows that account's settings. On personal ChatGPT plans, conversations may be used to improve the provider's models until you switch that off in the ChatGPT settings (**Data controls**).

## Disconnecting

**Disconnect**, in the menu of the row, removes the connection from NetSendo and signs NetSendo out at the provider. You are not told when that sign-out fails. Brain moves to another connected AI provider; without one it stops answering.

The switch in the row only stops NetSendo from using the plan; you stay signed in.

## Switching the feature off

The owner of the server can set `AI_CHATGPT_PLAN_ENABLED=false` in `.env`. It hides the provider, leaves an existing connection unused and stops all requests to it. The stored connection stays and works again when you turn the setting back on.

For Docker, edit the `.env` next to `docker-compose.yml`, then run `docker compose restart app scheduler queue webserver` (`up -d` alone does not apply this setting). Without Docker, run `php artisan config:cache` if you cache the configuration.

## Troubleshooting

- **The sign-in page refuses the code.** Switch on sign-in with a code in the security settings of your ChatGPT account, then ask for a new code.
- **The code has expired.** It is valid for 15 minutes. Press **Issue a new code**.
- **The row shows "Sign in again".** The sign-in is no longer valid. Use **Sign in again** in the menu of the row.
- **The row shows "Plan limit reached" or "Plan limit until …".** Wait; the plan comes back by itself.
- **"This ChatGPT plan does not include this access."** The connected ChatGPT account cannot be used this way.
- **"OpenAI does not accept connections from this server."** The plan cannot be used on this installation; connect a provider with an API key.
