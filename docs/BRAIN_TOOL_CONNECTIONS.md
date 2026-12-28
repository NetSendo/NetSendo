# Brain tool connections

Connect NetSendo Brain to a [Model Context Protocol](https://modelcontextprotocol.io/) server of another program, see which tools it offers, decide what each one may do and try the reading ones by hand (GOLD). The page is **Brain → Tools**, for the account owner only. NetSendo runs a tool only when the owner presses *Try it*.

## Switching it on

The feature is off by default. For Docker, add `BRAIN_TOOLS_ENABLED=true` to the `.env` next to `docker-compose.yml`, then run `docker compose restart app scheduler queue webserver` (`up -d` alone does not restart the containers after an `.env` edit).

Without Docker: set it in `.env`, run `php artisan config:cache` if you cache the configuration, and make sure Node.js is installed (NetSendo uses it to look up server names).

`BRAIN_TOOLS_ALLOW_PRIVATE_HOSTS=true` (default `false`) also allows servers on private addresses, including over plain `http`. Use it only for your own network. Signing in through the browser still needs a sign-in server on `https`.

Without GOLD the owner can still open the page and disconnect. Switching `BRAIN_TOOLS_ENABLED` off hides everything but erases nothing, so disconnect first.

## Connecting a server

Press *Add connection*, enter the server address (usually called "MCP server URL") and press *Check*. What you see next depends on the server:

- **Sign-in (OAuth with PKCE).** Tick the permissions you need (with none ticked the server decides), press *Connect* and confirm on the server's page, in the same browser. Where the server supports it, NetSendo registers itself as a client.
- **Your own client details.** If the server does not register clients, create an application there with the *Return address* shown in the dialog (`https://<your-domain>/brain/tools/oauth/callback`), then enter its client ID and, if given, its secret.
- **Access token.** For a server that offers no sign-in: create a token in that program and paste it.
- **No login.** Press *Connect*.

## Levels

Every new tool is **Off**. NetSendo suggests a level from the server's hints and the tool's name; you choose and save.

| Level | Meaning |
| --- | --- |
| Reads | Only looks up data. Only tools saved with this level can be tried. |
| Changes | Adds or changes data. |
| Sends | Sends something to other people. To save it, name the fields that hold the recipient, or mark that it uses no e-mail recipient. |
| Irreversible | Cannot be undone, for example deleting or buying. |

The level is your own statement: NetSendo cannot check what a tool really does, so read its description.

## Limits

- Only `https` and public addresses (unless the second switch is on); no user name, password or `#` part in the address. A name that has only IPv6 addresses is refused.
- Requests to the server itself follow no redirects: enter the final address.
- 200 tools per server, 40 switched-on tools per account. A tool whose definition is over 64 KB or whose name is over 191 characters is skipped.
- One tool call, or one reading of the tool list, may take 30 seconds (the list is tried twice if the server does not answer) and receive 2 MB. An answer is shown as text only, cut at 20,000 characters.

## What is stored

Access token, refresh token and client secret are stored encrypted and never sent back to the browser. The server address (including any key in it), client ID, permissions and tool definitions are stored as they are. Each tool run is noted in Brain's activity log (connection, tool, whether it worked, duration), without the data sent or received.

## When something changes

NetSendo contacts a server only when you connect, refresh, try a tool or disconnect, so problems and changes show up then. You are told in the panel, and on Telegram if it is connected.

- **Three failures in a row:** the connection shows *not working*. A successful *Refresh* restores it.
- **Sign-in no longer accepted:** the connection *needs to be connected again*; press *Connect again*. Expiring tokens are renewed automatically where the server allows it.
- **A tool's definition changes:** it is marked *changed* and keeps its level, so check it. A *Sends* tool whose chosen fields are gone is switched off.
- **A tool disappears:** if it had a level it shows as *not available* and counts towards the 40 until you switch it off.

## Disconnecting

*Disconnect* erases the tokens and client details and switches every tool off; the address and the tool list stay in the database. NetSendo asks the server to revoke sign-in tokens if the server offers that. A pasted token stays valid until you revoke it in the other program.
