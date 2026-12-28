# Brain tool connections

Connect NetSendo Brain to a [Model Context Protocol](https://modelcontextprotocol.io/) server of another program, see which tools it offers, decide what each one may do and try the reading ones by hand (GOLD). The page is **Brain → Tools**, for the account owner only. NetSendo runs a tool only when the owner presses *Try it*.

## Switching it on

The feature is off by default. For Docker, add `BRAIN_TOOLS_ENABLED=true` to the `.env` next to `docker-compose.yml`, then run `docker compose restart app scheduler queue webserver` (`up -d` alone does not apply this setting).

Without Docker: set it in `.env`, run `php artisan config:cache` if you cache the configuration, and make sure Node.js is installed (NetSendo uses it to look up server names).

`BRAIN_TOOLS_ALLOW_PRIVATE_HOSTS=true` (default `false`) also allows servers on private addresses. Use it only for your own network. The server's name must be known to DNS, not only to `/etc/hosts`; otherwise enter its IP address. Over plain `http` such a server works only with an access token or without a login: signing in through the browser needs `https` on the tool server and on its sign-in server (except on localhost).

Without GOLD the owner can still open the page and disconnect. Switching `BRAIN_TOOLS_ENABLED` off hides everything but erases nothing, so disconnect first.

## Connecting a server

Press *Add connection*, enter the server address (usually called "MCP server URL") and press *Check*. What you see next depends on the server:

- **Sign-in (OAuth with PKCE).** Tick the permissions you need (with none ticked the server decides), press *Connect* and confirm on the server's page, in the same browser. Where the server supports it, NetSendo registers itself as a client.
- **Your own client details.** If the server does not register clients, create an application there with the *Return address* shown in the dialog (`https://<your-domain>/brain/tools/oauth/callback`), then enter its client ID and, if given, its secret.
- **Access token.** For a server that offers no sign-in: create a token in that program and paste it.
- **No login.** Press *Connect*.

### Services with a page in the Marketplace

For these services *Marketplace* has a page that says what the tool server offers and opens *Add connection* with the address filled in. All three sign you in on their own page and register NetSendo by themselves, so there is nothing to paste.

| Service | What it is | Tool server address |
| --- | --- | --- |
| Aderlo Cloud | Hosting: mailboxes, domains and DNS, files, databases, backups | `https://aderlo.cloud/api/mcp` |
| Telofia | AI phone assistant: calls and transcripts, outbound calls, SMS, contacts, appointments | `https://telofia.com/api/mcp` |
| Voxiora | AI phone assistant: calls and transcripts, outbound calls, SMS, contacts, appointments | `https://voxiora.com/api/mcp` |

Telofia and Voxiora accept an outbound call or an SMS only when the request confirms that the person agreed to be contacted this way. Which tools you see depends on the permissions you tick when you connect.

## Levels

Press *Tools* on the connection to open the list. Every new tool is **Off**. NetSendo suggests a level from the server's hints and the tool's name; you choose and save. While the connection is connected, tools saved as *Reads* have a *Try it* link.

| Level | Meaning |
| --- | --- |
| Reads | Only looks up data. |
| Changes | Adds or changes data. |
| Sends | Sends something to other people. To save it, name the fields that hold the recipient, or mark that it uses no e-mail recipient. |
| Irreversible | Cannot be undone, for example deleting or buying. |

The level is your own statement: NetSendo cannot check what a tool really does, so read its description.

## Limits

- Only `https` and public addresses (unless the second switch is on); no user name, password or `#` part in the address. A name that has only IPv6 addresses is refused. NetSendo connects to the address it has checked; behind an outbound proxy (`HTTPS_PROXY`) the proxy makes the connection.
- Enter the server's final address: NetSendo does not follow redirects when it connects or runs a tool.
- 200 tools per server, 40 switched-on tools per account. A tool whose definition is over 64 KB or whose name is over 191 characters is skipped.
- One tool call, or one reading of the tool list, may take 30 seconds (the list is tried twice if the server does not answer) and receive 2 MB. An answer is shown as text only, cut at 20,000 characters.

## What is stored

Access token, refresh token and client secret are encrypted in the database and never sent back to the browser. During a sign-in the client secret is also in the session, until the sign-in ends or the session expires. The server address (including any key in it), client ID, permissions and tool definitions are stored as they are. Each tool run is noted in Brain's activity log (connection, tool, whether it worked, duration), without the data sent or received.

## When something changes

NetSendo contacts a server only when you connect, refresh, try a tool or disconnect. It looks for changes to the tools only on connecting and on *Refresh*. You get a message in the panel, and on Telegram if it is connected, after three failures in a row, when a new sign-in is needed and when a tool's definition has changed.

- **Three failures in a row:** the connection shows *not working*. A successful *Refresh* restores it.
- **Sign-in no longer accepted:** the connection *needs to be connected again*; press *Connect again*. NetSendo asks for the permissions you ticked, as far as the server still offers them. If it offers none of them any more, or has changed its way of signing in, disconnect the server and add it again; if it now wants a token, the page asks for one. Expiring tokens are renewed automatically where the server allows it.
- **The server refuses a tool because a permission is missing:** only that tool fails, the others keep working. To grant more, disconnect the server and add it again.
- **A tool's definition changes:** it is marked *changed* and keeps its level, so check it. A *Sends* tool whose chosen fields are gone is switched off.
- **A tool disappears:** no message is sent. After *Refresh*, a tool that had a level shows as *not available* and counts towards the 40 until you switch it off; one that was off is no longer listed.

## Disconnecting

*Disconnect* erases the tokens and client details and switches every tool off; the address and the tool list stay in the database. Then NetSendo asks the server to revoke the sign-in tokens, if the server offers that. You are not told when this fails, so to be sure remove NetSendo in the other program as well. A pasted token stays valid until you revoke it there.
