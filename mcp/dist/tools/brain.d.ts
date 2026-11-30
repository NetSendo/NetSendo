/**
 * NetSendo MCP Server - Brain conversation tools
 *
 * Let an agent hold conversations with NetSendo Brain (the account's AI
 * marketing assistant): list, read, start, rename and delete conversations,
 * send messages, and decide the plans Brain proposes in them.
 *
 * Reading needs the brain:read permission, everything else brain:write.
 */
import type { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js';
import type { NetSendoApiClient } from '../api-client.js';
export declare function registerBrainTools(server: McpServer, api: NetSendoApiClient): void;
//# sourceMappingURL=brain.d.ts.map