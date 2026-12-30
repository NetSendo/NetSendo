/**
 * NetSendo MCP Server - Brain tools
 *
 * Let an agent hold conversations with NetSendo Brain (the account's AI
 * marketing assistant): list, read, start, rename and delete conversations,
 * send messages, decide the plans Brain proposes in them, and manage Brain's
 * projects (the owner's separate businesses).
 *
 * Reading needs the brain:read permission, everything else brain:write.
 */

import { z } from 'zod';
import type { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js';
import type { NetSendoApiClient } from '../api-client.js';
import { compact, fail, ok } from './helpers.js';

interface ApiMessage {
  id: number;
  role: string;
  content: string;
  metadata?: Record<string, unknown> | null;
  plan?: unknown;
  created_at: string | null;
}

interface ApiConversation {
  id: number;
  title: string | null;
  channel: string;
  status: string;
  message_count: number;
  last_activity_at: string | null;
  created_at: string | null;
  messages?: ApiMessage[];
  // Only for an account with projects
  project?: { id: number; name: string } | null;
  project_choice?: 'auto' | 'manual';
}

interface ApiProject {
  id: number;
  name: string;
  aliases: string[];
  description: string | null;
  rules: string | null;
  default_mailbox_id: number | null;
  brand_id: number | null;
  autonomous: boolean;
  archived: boolean;
  counts: Record<string, number>;
  // Not for an archived project
  stats?: {
    revenue_30d: Array<{ currency: string; amount: number }>;
    sales_30d: number;
    sends_this_week: number;
    sends_limit: number | null;
  };
}

interface Paginated<T> {
  data: T[];
  current_page: number;
  last_page: number;
  total: number;
}

/** By type of resource: the ids that exist, and (with brain:write) what could be assigned and where it is now */
interface ApiProjectResources {
  assigned: Record<string, number[]>;
  options?: Record<string, Array<{ id: number; name: string; detail: string; project: string | null; default?: boolean }>>;
}

/** A Brain reply waits for an AI model, sometimes with several agent steps. */
const CHAT_TIMEOUT_MS = 115_000;

const PREVIEW_LENGTH = 200;

const projectChoice = z
  .union([z.enum(['auto', 'none']), z.number().int()])
  .optional()
  .describe(
    'The project of the conversation: "auto" (Brain recognises it from each message), "none" (work on the whole account) or a project id from list_brain_projects. A project given by id stays until changed. Omit to keep what the conversation has.'
  );

const projectFields = {
  aliases: z.array(z.string().min(2).max(80)).max(10).optional().describe('Other names of the project that may stand in a message (replaces the list)'),
  description: z.string().max(2000).nullable().optional().describe('What this business is; Brain reads it'),
  rules: z.string().max(3000).nullable().optional().describe('Rules Brain follows when working for this project'),
  default_mailbox_id: z.number().int().nullable().optional().describe('Mailbox this project sends from (see list_mailboxes)'),
  brand_id: z.number().int().nullable().optional().describe('Brand of the project'),
  autonomous: z.boolean().optional().describe('Brain works on this project by itself in the background (GOLD)'),
};

const resourceIds = (what: string) => z.array(z.number().int()).optional().describe(`All ${what} of the project (replaces them; [] removes all; omit to leave them)`);

/** The types of ProjectResources::TYPES, under the names the API takes */
const resourceFields = {
  list: resourceIds('contact list IDs'),
  mailbox: resourceIds('mailbox IDs'),
  stripe_product: resourceIds('Stripe product IDs'),
  polar_product: resourceIds('Polar product IDs'),
  tpay_product: resourceIds('Tpay product IDs'),
  connection: resourceIds('tool connection IDs'),
};

function projectStamp(conversation: ApiConversation) {
  return conversation.project_choice === undefined
    ? {}
    : { project: conversation.project ?? null, project_choice: conversation.project_choice };
}

function summary(conversation: ApiConversation) {
  const last = conversation.messages?.[0];

  return {
    id: conversation.id,
    title: conversation.title,
    channel: conversation.channel,
    status: conversation.status,
    message_count: conversation.message_count,
    last_activity_at: conversation.last_activity_at,
    created_at: conversation.created_at,
    ...projectStamp(conversation),
    last_message: last
      ? {
          role: last.role,
          preview: last.content.length > PREVIEW_LENGTH ? `${last.content.slice(0, PREVIEW_LENGTH)}…` : last.content,
        }
      : null,
  };
}

/** Send one message to Brain and shape its reply for the model. */
async function chat(
  api: NetSendoApiClient,
  data: { message: string; conversation_id?: number; force_new?: boolean; project?: 'auto' | 'none' | number },
) {
  const res = await api.request<Record<string, unknown>>('post', '/brain/chat', {
    data: compact(data),
    timeout: CHAT_TIMEOUT_MS,
  });
  const { message, response, conversation_id, title, type, ...rest } = res;

  return {
    conversation_id: conversation_id ?? null,
    title: title ?? null,
    type: type ?? 'message',
    reply: message ?? response ?? null,
    ...rest,
  };
}

const CHAT_NOTES = `Brain answers in the user's configured language and works in the account's Brain mode:
- type "approval_request": Brain proposes a plan (plan_id, plan.steps) and waits. Do NOT approve it yourself — show the plan to the user and call decide_brain_plan only with their explicit decision.
- type "info_request": Brain needs more details; answer in the same conversation.
- in autonomous mode Brain may carry out plans (create and send campaigns) right away.
A reply can take up to two minutes. If the call times out, Brain still finishes: read the reply later with get_brain_conversation.`;

export function registerBrainTools(server: McpServer, api: NetSendoApiClient) {
  server.tool(
    'list_brain_conversations',
    `List conversations with NetSendo Brain, the most recently active first (20 per page). Each item has the title, channel ("web" = panel, "api" = agents and MCP, "telegram"), message count and a preview of the last message. Conversations without any message are not listed. Requires brain:read.`,
    {
      page: z.number().int().min(1).optional().describe('Page number (default 1)'),
      channel: z.enum(['web', 'api', 'telegram']).optional().describe('Only conversations from this channel'),
      search: z.string().max(120).optional().describe('Only conversations whose title contains this text'),
      project: z
        .union([z.literal('none'), z.number().int()])
        .optional()
        .describe('Only conversations of this project id, or "none" for those without a project'),
    },
    async ({ project, ...input }) => {
      try {
        // The API reads the filter from the query string, where an id is text
        const params = compact({ ...input, project: project === undefined ? undefined : String(project) });
        const res = await api.request<Paginated<ApiConversation>>('get', '/brain/conversations', { params });
        return ok({
          conversations: res.data.map(summary),
          page: res.current_page,
          last_page: res.last_page,
          total: res.total,
        });
      } catch (error) {
        return fail(error);
      }
    }
  );

  server.tool(
    'get_brain_conversation',
    `Read one Brain conversation with its messages, oldest first. A message that carries a plan still waiting for a decision has a "plan" (id, title, steps) — decide it with decide_brain_plan once the user has. Requires brain:read.`,
    {
      conversation_id: z.number().int().describe('Conversation ID (from list_brain_conversations or send_brain_message)'),
      last: z.number().int().min(1).max(200).optional().describe('Return only the last N messages (default: all)'),
    },
    async ({ conversation_id, last }) => {
      try {
        const res = await api.request<ApiConversation>('get', `/brain/conversations/${conversation_id}`);
        const messages = (res.messages ?? []).map((message) => ({
          id: message.id,
          role: message.role,
          content: message.content,
          created_at: message.created_at,
          ...(message.plan ? { plan: message.plan } : {}),
        }));

        return ok({
          id: res.id,
          title: res.title,
          channel: res.channel,
          status: res.status,
          message_count: res.message_count,
          last_activity_at: res.last_activity_at,
          ...projectStamp(res),
          messages: last ? messages.slice(-last) : messages,
        });
      } catch (error) {
        return fail(error);
      }
    }
  );

  server.tool(
    'create_brain_conversation',
    `Start a new conversation with NetSendo Brain, optionally with a title and a first message. Without a message the conversation stays empty (and unlisted) until send_brain_message is called with its conversation_id. With a message, Brain's reply is returned too, and Brain may name the conversation itself when no title is given.

${CHAT_NOTES}

Requires brain:write.`,
    {
      title: z.string().min(1).max(120).optional().describe('Conversation title shown in the Brain panel'),
      message: z.string().min(1).max(5000).optional().describe('First message to Brain'),
      project: projectChoice,
    },
    async ({ title, message, project }) => {
      try {
        const conversation = await api.request<ApiConversation>('post', '/brain/conversations', { data: compact({ title, project }) });

        if (!message) {
          return ok({ success: true, conversation: summary(conversation) });
        }

        return ok({ success: true, ...(await chat(api, { message, conversation_id: conversation.id })) });
      } catch (error) {
        return fail(error);
      }
    }
  );

  server.tool(
    'send_brain_message',
    `Send a message to NetSendo Brain and get its reply. Pass conversation_id to continue a conversation (Brain sees its history); a deleted or unknown id answers 404. Without conversation_id the message continues the latest agent conversation if it was active in the last two hours, otherwise a new one starts; new_conversation=true always starts a new one. The reply carries the conversation_id to continue with.

${CHAT_NOTES}

Requires brain:write.`,
    {
      message: z.string().min(1).max(5000).describe('What to tell or ask Brain'),
      conversation_id: z.number().int().optional().describe('Conversation to continue'),
      new_conversation: z.boolean().optional().describe('Start a new conversation (ignored when conversation_id is given)'),
      project: projectChoice,
    },
    async ({ message, conversation_id, new_conversation, project }) => {
      try {
        return ok(await chat(api, { message, conversation_id, force_new: new_conversation, project }));
      } catch (error) {
        return fail(error);
      }
    }
  );

  server.tool(
    'update_brain_conversation',
    `Rename a Brain conversation, choose its project, or both (give a title, a project or both). A new project applies to the next messages; plans and goals already made keep theirs. Requires brain:write.`,
    {
      conversation_id: z.number().int().describe('Conversation ID'),
      title: z.string().min(1).max(120).optional().describe('New title'),
      project: projectChoice,
    },
    async ({ conversation_id, title, project }) => {
      try {
        const res = await api.request<ApiConversation>('put', `/brain/conversations/${conversation_id}`, {
          data: compact({ title, project }),
        });
        return ok({ success: true, conversation: summary(res) });
      } catch (error) {
        return fail(error);
      }
    }
  );

  server.tool(
    'delete_brain_conversation',
    `Delete a Brain conversation and all its messages. This cannot be undone — confirm with the user first. Plans and goals started in the conversation are kept (only their link to it is removed). Requires brain:write.`,
    {
      conversation_id: z.number().int().describe('Conversation ID'),
    },
    async ({ conversation_id }) => {
      try {
        const res = await api.request<Record<string, unknown>>('delete', `/brain/conversations/${conversation_id}`);
        return ok({ success: true, ...res });
      } catch (error) {
        return fail(error);
      }
    }
  );

  server.tool(
    'decide_brain_plan',
    `Approve or reject a plan Brain proposed (type "approval_request" from send_brain_message, or a "plan" on a message in get_brain_conversation). Approving lets Brain carry it out — that can create and SEND campaigns to real subscribers — so call this only with the user's explicit decision on that plan. An approved plan is queued; its result is posted into the conversation (read it with get_brain_conversation). A plan with no pending approval answers 404. Requires brain:write.`,
    {
      plan_id: z.number().int().describe('Plan ID (plan_id / plan.id)'),
      approved: z.boolean().describe('true = approve and run, false = reject'),
      reason: z.string().max(1000).optional().describe('Why it was rejected (kept with the decision)'),
    },
    async ({ plan_id, approved, reason }) => {
      try {
        const res = await api.request<Record<string, unknown>>('post', `/brain/plans/${plan_id}/approve`, {
          data: compact({ approved, reason }),
        });
        return ok({ success: true, plan_id, ...res });
      } catch (error) {
        return fail(error);
      }
    }
  );

  server.tool(
    'list_brain_projects',
    `List Brain's projects: the separate businesses of the owner. A project gives Brain its own description, rules, knowledge and default mailbox; it steers Brain and does not forbid anything. Each project has id, name, aliases, description, rules, default_mailbox_id, brand_id, autonomous, archived and counts; unless archived also stats: revenue_30d by currency, sales_30d, sends_this_week and sends_limit (null = no limit). Requires brain:read.`,
    {
      active: z.boolean().optional().describe('Only projects that are not archived'),
    },
    async ({ active }) => {
      try {
        // Left out rather than sent as false: without it the API gives the archived ones too
        return ok(await api.request<{ projects: ApiProject[] }>('get', '/brain/projects', { params: active ? { active: 1 } : {} }));
      } catch (error) {
        return fail(error);
      }
    }
  );

  server.tool(
    'get_brain_project',
    `Read one Brain project. Requires brain:read.`,
    {
      project_id: z.number().int().describe('Project ID (from list_brain_projects)'),
    },
    async ({ project_id }) => {
      try {
        return ok(await api.request<{ project: ApiProject }>('get', `/brain/projects/${project_id}`));
      } catch (error) {
        return fail(error);
      }
    }
  );

  server.tool(
    'create_brain_project',
    `Create a Brain project for one of the owner's businesses. The name must be new in the account. Requires brain:write.`,
    {
      name: z.string().min(1).max(80).describe('Project name'),
      ...projectFields,
    },
    async (input) => {
      try {
        const res = await api.request<{ project: ApiProject }>('post', '/brain/projects', { data: compact(input) });
        return ok({ success: true, ...res });
      } catch (error) {
        return fail(error);
      }
    }
  );

  server.tool(
    'update_brain_project',
    `Change, archive or restore a Brain project. Only the fields you pass change; null clears a description, rules, mailbox or brand. archived true archives the project: it and its knowledge are kept and Brain stops working in it; prefer this to delete_brain_project unless the user asked to delete. archived false restores it. Requires brain:write.`,
    {
      project_id: z.number().int().describe('Project ID'),
      name: z.string().min(1).max(80).optional().describe('New name'),
      ...projectFields,
      archived: z.boolean().optional().describe('true = archive the project, false = restore it'),
    },
    async ({ project_id, archived, ...changes }) => {
      try {
        const data = compact(changes);
        const path = `/brain/projects/${project_id}`;
        let res: { project: ApiProject } | undefined;

        // The API archives through a route of its own; the fields are saved first
        if (Object.keys(data).length > 0 || archived === undefined) {
          res = await api.request<{ project: ApiProject }>('put', path, { data });
        }
        if (archived !== undefined) {
          try {
            res = await api.request<{ project: ApiProject }>('post', `${path}/archive`, { data: { archived } });
          } catch (error) {
            if (!res) throw error;

            // The fields are in already: a bare error would read as nothing having changed
            const failure = fail(error);
            failure.content[0].text = `The fields were saved (${Object.keys(data).join(', ')}), but ${archived ? 'archiving' : 'restoring'} the project failed. ${failure.content[0].text}`;
            return failure;
          }
        }

        return ok({ success: true, ...res });
      } catch (error) {
        return fail(error);
      }
    }
  );

  server.tool(
    'get_brain_project_resources',
    `Read what belongs to a Brain project: its contact lists, mailboxes, products and tool connections. assigned holds the ids of the project by type: list, mailbox, stripe_product, polar_product, tpay_product, connection. options is there only for a key with brain:write and names, by the same types, everything that can be assigned: id, name, detail and project: the name of the other project that holds it, never an id (several names joined by ", " for a tool connection), or null. A mailbox option also has default: true if it is this project's default sending mailbox. A list, mailbox or product belongs to at most one project; a tool connection may serve several. Requires brain:read.`,
    {
      project_id: z.number().int().describe('Project ID (from list_brain_projects)'),
    },
    async ({ project_id }) => {
      try {
        return ok(await api.request<ApiProjectResources>('get', `/brain/projects/${project_id}/resources`));
      } catch (error) {
        return fail(error);
      }
    }
  );

  server.tool(
    'set_brain_project_resources',
    `Set the contact lists, mailboxes, products and tool connections of a Brain project. Each type you pass is REPLACED by the ids given: an empty array removes all of that type, and a type you leave out is not touched. A list, mailbox or product belongs to at most one project, so one assigned to another project moves to this one; a tool connection may serve several. Changing lists or products also moves the project of past sales in the background. Read the current state with get_brain_project_resources first. A given type is replaced by those of its ids that exist in the account, so a list of only wrong ids leaves the type empty: check assigned in the result. Requires brain:write.`,
    {
      project_id: z.number().int().describe('Project ID (from list_brain_projects)'),
      ...resourceFields,
    },
    async ({ project_id, ...types }) => {
      try {
        const res = await api.request<{ project: ApiProject; assigned: ApiProjectResources['assigned'] }>('put', `/brain/projects/${project_id}/resources`, {
          data: compact(types),
        });
        return ok({ success: true, ...res });
      } catch (error) {
        return fail(error);
      }
    }
  );

  server.tool(
    'delete_brain_project',
    `Delete a Brain project. This is permanent and cannot be undone, so call this only with the user's explicit decision on that project and on what happens to its knowledge. By default the knowledge entries are kept and become shared by the whole account; knowledge "delete" removes them for good. Its conversations are kept and go back to recognising the project. Requires brain:write.`,
    {
      project_id: z.number().int().describe('Project ID'),
      knowledge: z.enum(['share', 'delete']).optional().describe('What happens to the knowledge of the project: "share" (default) or "delete"'),
    },
    async ({ project_id, knowledge }) => {
      try {
        const res = await api.request<Record<string, unknown>>('delete', `/brain/projects/${project_id}`, {
          params: compact({ knowledge }),
        });
        return ok({ success: true, project_id, ...res });
      } catch (error) {
        return fail(error);
      }
    }
  );
}
