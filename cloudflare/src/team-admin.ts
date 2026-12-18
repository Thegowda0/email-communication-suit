import type { Env } from "./types";
import { json, safeEqual } from "./security";

type Row = Record<string, unknown>;
const authorized = (request: Request, env: Env): boolean => {
  const value = request.headers.get("authorization") ?? "";
  return !!env.API_BEARER_TOKEN && safeEqual(value, `Bearer ${env.API_BEARER_TOKEN}`);
};
const object = (value: unknown): value is Record<string, unknown> =>
  !!value && typeof value === "object" && !Array.isArray(value);
const text = (value: unknown, max = 120): string =>
  typeof value === "string" ? value.trim().slice(0, max) : "";
export function slugifyTeamName(value: string): string {
  return value.normalize("NFKD").toLowerCase().replace(/[^a-z0-9]+/g, "-").replace(/^-|-$/g, "").slice(0, 90);
}
const validAgentId = (value: unknown): value is string =>
  typeof value === "string" && /^[A-Za-z0-9_.:@-]{1,100}$/.test(value);

async function body(request: Request): Promise<Record<string, unknown> | null> {
  try { const value: unknown = await request.json(); return object(value) ? value : null; }
  catch { return null; }
}
function requireAdmin(request: Request, env: Env): Response | null {
  return authorized(request, env) ? null : json({ error: "unauthorized" }, 401);
}

export async function listTeams(request: Request, env: Env): Promise<Response> {
  const denied = requireAdmin(request, env); if (denied) return denied;
  const teams = await env.DB.prepare(`SELECT t.id,t.name,t.slug,t.status,t.created_at,
    COUNT(tm.agent_id) AS member_count
    FROM teams t LEFT JOIN team_members tm ON tm.team_id=t.id
    GROUP BY t.id ORDER BY t.name COLLATE NOCASE`).all<Row>();
  return json({ items: teams.results ?? [] });
}
export async function createTeam(request: Request, env: Env): Promise<Response> {
  const denied = requireAdmin(request, env); if (denied) return denied;
  const input = await body(request); if (!input) return json({ error: "invalid_json" }, 400);
  const name = text(input.name, 100), slug = slugifyTeamName(text(input.slug, 100) || name);
  if (!name || !slug) return json({ error: "valid_team_name_required" }, 400);
  const now = new Date().toISOString();
  try {
    const result = await env.DB.prepare("INSERT INTO teams (name,slug,status,created_at) VALUES (?,?,'active',?) RETURNING id,name,slug,status,created_at")
      .bind(name, slug, now).first<Row>();
    return json({ team: result }, 201);
  } catch {
    return json({ error: "team_slug_already_exists_or_create_failed" }, 409);
  }
}
export async function setTeamMember(request: Request, env: Env, teamId: number): Promise<Response> {
  const denied = requireAdmin(request, env); if (denied) return denied;
  const input = await body(request); if (!input) return json({ error: "invalid_json" }, 400);
  const agentId = input.agent_id;
  const role = input.role === "manager" ? "manager" : input.role === "agent" || input.role === undefined ? "agent" : null;
  if (!validAgentId(agentId) || !role) return json({ error: "valid_agent_id_and_role_required" }, 400);
  const eligible = input.eligible === false ? 0 : 1;
  const cap = input.max_open_threads === undefined ? 0 : Number(input.max_open_threads);
  if (!Number.isSafeInteger(cap) || cap < 0 || cap > 10000) return json({ error: "invalid_max_open_threads" }, 400);
  const exists = await env.DB.prepare("SELECT id FROM teams WHERE id=?").bind(teamId).first();
  if (!exists) return json({ error: "team_not_found" }, 404);
  await env.DB.batch([
    env.DB.prepare(`INSERT INTO team_members (team_id,agent_id,role,eligible,max_open_threads)
      VALUES (?,?,?,?,?) ON CONFLICT(team_id,agent_id) DO UPDATE SET
      role=excluded.role,eligible=excluded.eligible,max_open_threads=excluded.max_open_threads`)
      .bind(teamId, agentId, role, eligible, cap),
    env.DB.prepare("INSERT INTO agent_presence (agent_id,available,open_thread_count,max_open_threads,updated_at) VALUES (?,0,0,?,?) ON CONFLICT(agent_id) DO UPDATE SET max_open_threads=CASE WHEN excluded.max_open_threads>0 THEN excluded.max_open_threads ELSE agent_presence.max_open_threads END,updated_at=excluded.updated_at")
      .bind(agentId, cap, new Date().toISOString()),
  ]);
  return json({ status: "saved", team_id: teamId, agent_id: agentId, role, eligible: !!eligible, max_open_threads: cap });
}
export async function listAgents(request: Request, env: Env): Promise<Response> {
  const denied = requireAdmin(request, env); if (denied) return denied;
  const result = await env.DB.prepare(`SELECT ap.agent_id,ap.available,ap.open_thread_count,ap.max_open_threads,ap.last_assigned_at,ap.updated_at,
    (SELECT COUNT(*) FROM team_members tm WHERE tm.agent_id=ap.agent_id AND tm.eligible=1) AS eligible_team_count
    FROM agent_presence ap ORDER BY ap.agent_id`).all<Row>();
  return json({ items: result.results ?? [] });
}
export async function updateAgentPresence(request: Request, env: Env, agentId: string): Promise<Response> {
  const denied = requireAdmin(request, env); if (denied) return denied;
  if (!validAgentId(agentId)) return json({ error: "invalid_agent_id" }, 400);
  const input = await body(request); if (!input || typeof input.available !== "boolean") return json({ error: "available_boolean_required" }, 400);
  const cap = input.max_open_threads === undefined ? null : Number(input.max_open_threads);
  if (cap !== null && (!Number.isSafeInteger(cap) || cap < 0 || cap > 10000)) return json({ error: "invalid_max_open_threads" }, 400);
  const now = new Date().toISOString();
  await env.DB.prepare(`INSERT INTO agent_presence (agent_id,available,open_thread_count,max_open_threads,updated_at)
    VALUES (?,?,0,?,?) ON CONFLICT(agent_id) DO UPDATE SET available=excluded.available,
    max_open_threads=CASE WHEN ? IS NULL THEN agent_presence.max_open_threads ELSE ? END,updated_at=excluded.updated_at`)
    .bind(agentId, input.available ? 1 : 0, cap ?? 0, now, cap, cap).run();
  return json({ status: "saved", agent_id: agentId, available: input.available, max_open_threads: cap });
}
export async function listPools(request: Request, env: Env): Promise<Response> {
  const denied = requireAdmin(request, env); if (denied) return denied;
  const result = await env.DB.prepare(`SELECT p.pool_key,p.name,p.status,COUNT(pm.agent_id) AS member_count
    FROM agent_pools p LEFT JOIN agent_pool_members pm ON pm.pool_key=p.pool_key
    GROUP BY p.pool_key ORDER BY p.name COLLATE NOCASE`).all<Row>();
  return json({ items: result.results ?? [] });
}
export async function createPool(request: Request, env: Env): Promise<Response> {
  const denied = requireAdmin(request, env); if (denied) return denied;
  const input = await body(request); if (!input) return json({ error: "invalid_json" }, 400);
  const name = text(input.name, 100), poolKey = text(input.pool_key, 90).toLowerCase().replace(/[^a-z0-9_-]/g, "-") || slugifyTeamName(name);
  if (!name || !poolKey) return json({ error: "valid_pool_name_required" }, 400);
  try {
    await env.DB.prepare("INSERT INTO agent_pools (pool_key,name,status) VALUES (?,?,'active')").bind(poolKey, name).run();
    return json({ pool: { pool_key: poolKey, name, status: "active" } }, 201);
  } catch { return json({ error: "pool_key_already_exists_or_create_failed" }, 409); }
}
export async function setPoolMember(request: Request, env: Env, poolKey: string): Promise<Response> {
  const denied = requireAdmin(request, env); if (denied) return denied;
  const input = await body(request); if (!input) return json({ error: "invalid_json" }, 400);
  if (!validAgentId(input.agent_id)) return json({ error: "valid_agent_id_required" }, 400);
  const exists = await env.DB.prepare("SELECT pool_key FROM agent_pools WHERE pool_key=? AND status='active'").bind(poolKey).first();
  if (!exists) return json({ error: "active_pool_not_found" }, 404);
  const eligible = input.eligible === false ? 0 : 1;
  await env.DB.prepare("INSERT INTO agent_pool_members (pool_key,agent_id,eligible) VALUES (?,?,?) ON CONFLICT(pool_key,agent_id) DO UPDATE SET eligible=excluded.eligible")
    .bind(poolKey, input.agent_id, eligible).run();
  await env.DB.prepare("INSERT INTO agent_presence (agent_id,available,open_thread_count,updated_at) VALUES (?,0,0,?) ON CONFLICT(agent_id) DO NOTHING")
    .bind(input.agent_id, new Date().toISOString()).run();
  return json({ status: "saved", pool_key: poolKey, agent_id: input.agent_id, eligible: !!eligible });
}
