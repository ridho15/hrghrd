// KPI aggregation — turns raw activity intervals into per-employee rollups.
// Ranges can be given as local dates (fromDate/toDate, interpreted in EACH
// employee's own timezone) or as raw ISO instants (from/to).
import { db, listCategories } from './db.mjs';
import {
  safeTz, dateRangeUtc, localDateOf, addDays, isWeekend, isValidDate, daysBetween,
} from './tz.mjs';

const MAX_RANGE_DAYS = 400;

function rangeClause(from, to) {
  const parts = [], params = [];
  if (from) { parts.push('started_at >= ?'); params.push(from); }
  if (to)   { parts.push('started_at <= ?'); params.push(to); }
  return { where: parts.length ? 'AND ' + parts.join(' AND ') : '', params };
}

// Resolve a query into ISO bounds for one employee.
export function resolveRange(emp, q = {}) {
  const tz = safeTz(emp.timezone);
  if (isValidDate(q.fromDate) && isValidDate(q.toDate) && q.fromDate <= q.toDate
      && daysBetween(q.fromDate, q.toDate) <= MAX_RANGE_DAYS) {
    return { ...dateRangeUtc(q.fromDate, q.toDate, tz), fromDate: q.fromDate, toDate: q.toDate, tz };
  }
  return { from: q.from || null, to: q.to || null, fromDate: null, toDate: null, tz };
}

// Transparent KPI score (0-100):
//   hoursScore        = min(activeHours / (targetHours × expectedDays), 1) × 100
//   activityScore     = active / (active + idle) × 100
//   productivityScore = productive / active × 100
//   score = 0.5×hours + 0.2×activity + 0.3×productivity
export function kpiScore({ active_seconds, working_seconds, productive_seconds, target_hours, days }) {
  const target = target_hours >= 1 && target_hours <= 24 ? target_hours : 8;
  const targetSeconds = target * 3600 * Math.max(days, 1);
  const hoursScore = Math.min((active_seconds || 0) / targetSeconds, 1) * 100;
  const activityPct = working_seconds > 0 ? active_seconds / working_seconds : 0;
  const productivePct = active_seconds > 0 ? (productive_seconds || 0) / active_seconds : 0;
  const score = 0.5 * hoursScore + 0.2 * activityPct * 100 + 0.3 * productivePct * 100;
  const r1 = (x) => Math.round(x * 10) / 10;
  return {
    score: r1(score),
    hoursScore: r1(hoursScore),
    activityScore: r1(activityPct * 100),
    productivityScore: r1(productivePct * 100),
    activityPct: r1(activityPct * 100),
    productivePct: r1(productivePct * 100),
  };
}

function categoryLookupMap() {
  const map = new Map();
  for (const c of listCategories()) {
    const k = String(c.app_name || '').trim().toLowerCase();
    if (k) map.set(k, c.category);
  }
  return map;
}

function resolveCategory(catMap, appName, siteDomain) {
  const site = String(siteDomain || '').trim().toLowerCase();
  if (site && catMap.has(site)) return catMap.get(site);
  const app = String(appName || '').trim().toLowerCase();
  if (app && catMap.has(app)) return catMap.get(app);
  return 'neutral';
}

function intervalItems(row) {
  const totalSec = Number(row.active_seconds || 0);
  if (row.app_breakdown) {
    try {
      const raw = JSON.parse(row.app_breakdown);
      if (Array.isArray(raw) && raw.length > 0) {
        const clean = raw
          .filter(it => it && typeof it === 'object' && Number(it.active_seconds) > 0)
          .map(it => ({
            app_name: String(it.app_name || row.foreground_app || '').trim(),
            website_domain: it.website_domain ? String(it.website_domain).trim().toLowerCase() : null,
            active_seconds: Number(it.active_seconds || 0),
          }));
        const sum = clean.reduce((a, b) => a + b.active_seconds, 0);
        if (clean.length > 0 && sum > 0) {
          if (sum <= totalSec) return clean;
          const scale = totalSec / sum;
          return clean.map(it => ({ ...it, active_seconds: Math.round(it.active_seconds * scale) }));
        }
      }
    } catch {}
  }
  return [{
    app_name: row.foreground_app ? String(row.foreground_app).trim() : '',
    website_domain: row.website_domain ? String(row.website_domain).trim().toLowerCase() : null,
    active_seconds: totalSec,
  }];
}

function productivityBreakdown(employeeId, from, to) {
  const { where, params } = rangeClause(from, to);
  const catMap = categoryLookupMap();
  const rows = db.prepare(`
    SELECT foreground_app, website_domain, app_breakdown, active_seconds
    FROM activity_intervals
    WHERE employee_id = ? ${where}
  `).all(employeeId, ...params);
  const out = { productive: 0, neutral: 0, unproductive: 0 };
  for (const r of rows) {
    for (const item of intervalItems(r)) {
      const cat = resolveCategory(catMap, item.app_name, item.website_domain);
      if (cat in out) out[cat] += item.active_seconds;
    }
  }
  return out;
}

function topApps(employeeId, from, to, limit = 3) {
  const { where, params } = rangeClause(from, to);
  const catMap = categoryLookupMap();
  const rows = db.prepare(`
    SELECT foreground_app, website_domain, app_breakdown, active_seconds
    FROM activity_intervals
    WHERE employee_id = ? ${where}
  `).all(employeeId, ...params);

  const grouped = new Map();
  for (const r of rows) {
    for (const item of intervalItems(r)) {
      if (!item.app_name) continue;
      const key = item.app_name.toLowerCase();
      const cat = catMap.get(key) || 'neutral';
      const cur = grouped.get(key) || { app_name: item.app_name, category: cat, active_seconds: 0 };
      cur.active_seconds += item.active_seconds;
      grouped.set(key, cur);
    }
  }
  return [...grouped.values()]
    .filter(a => a.active_seconds > 0)
    .sort((a, b) => b.active_seconds - a.active_seconds)
    .slice(0, limit);
}

function topWebsites(employeeId, from, to, limit = 10) {
  const { where, params } = rangeClause(from, to);
  const catMap = categoryLookupMap();
  const rows = db.prepare(`
    SELECT foreground_app, website_domain, app_breakdown, active_seconds
    FROM activity_intervals
    WHERE employee_id = ? ${where}
  `).all(employeeId, ...params);

  const grouped = new Map();
  for (const r of rows) {
    for (const item of intervalItems(r)) {
      if (!item.website_domain) continue;
      const key = item.website_domain.toLowerCase();
      const cat = catMap.get(key) || 'neutral';
      const cur = grouped.get(key) || { domain: item.website_domain, category: cat, active_seconds: 0 };
      cur.active_seconds += item.active_seconds;
      grouped.set(key, cur);
    }
  }
  return [...grouped.values()]
    .filter(w => w.active_seconds > 0)
    .sort((a, b) => b.active_seconds - a.active_seconds)
    .slice(0, limit);
}

// Local dates (in the employee's timezone) on which there was any activity.
function activeLocalDates(employeeId, from, to, tz) {
  const { where, params } = rangeClause(from, to);
  const hours = db.prepare(`
    SELECT DISTINCT substr(started_at, 1, 13) AS h FROM activity_intervals
    WHERE employee_id = ? ${where}
  `).all(employeeId, ...params);
  const set = new Set();
  for (const { h } of hours) set.add(localDateOf(new Date(h + ':00:00Z'), tz));
  return set;
}

// Days the employee was expected to work in the range: past weekdays (local),
// plus any weekend day they actually worked. Today only counts once there is
// activity, so the score isn't penalised for a day that has barely started.
function expectedDays(range, activeDates) {
  if (!range.fromDate) return Math.max(activeDates.size, 1);
  const today = localDateOf(new Date(), range.tz);
  const last = range.toDate < today ? range.toDate : today;
  let n = 0;
  for (let d = range.fromDate; d <= last; d = addDays(d, 1)) {
    if (d === today && !activeDates.has(d)) continue;
    if (!isWeekend(d) || activeDates.has(d)) n++;
  }
  return Math.max(n, 1);
}

export function employeeSummary(employeeId, q = {}, { appLimit = 3, siteLimit = 10 } = {}) {
  const emp = db.prepare('SELECT * FROM employees WHERE id = ?').get(employeeId);
  if (!emp) return null;
  const range = resolveRange(emp, q);
  const { where, params } = rangeClause(range.from, range.to);
  const agg = db.prepare(`
    SELECT COALESCE(SUM(active_seconds),0) AS active_seconds,
           COALESCE(SUM(idle_seconds),0)   AS idle_seconds,
           COALESCE(SUM(keystrokes),0)     AS keystrokes,
           COALESCE(SUM(mouse_moves),0)    AS mouse_moves
    FROM activity_intervals WHERE employee_id = ? ${where}
  `).get(employeeId, ...params);

  const working_seconds = agg.active_seconds + agg.idle_seconds;
  const activeDates = activeLocalDates(employeeId, range.from, range.to, range.tz);
  const days = expectedDays(range, activeDates);
  const prod = productivityBreakdown(employeeId, range.from, range.to);

  return {
    employee: {
      id: emp.id, name: emp.name, email: emp.email, hris_user_id: emp.hris_user_id ?? null,
      department: emp.department, position: emp.position,
      target_hours: emp.target_hours, timezone: range.tz, active: emp.active,
    },
    range: { from: range.from, to: range.to, fromDate: range.fromDate, toDate: range.toDate },
    working_seconds,
    active_seconds: agg.active_seconds,
    idle_seconds: agg.idle_seconds,
    keystrokes: agg.keystrokes,
    mouse_moves: agg.mouse_moves,
    productivity: prod,
    top_apps: topApps(employeeId, range.from, range.to, appLimit),
    top_websites: topWebsites(employeeId, range.from, range.to, siteLimit),
    days,
    active_days: activeDates.size,
    kpi: kpiScore({
      active_seconds: agg.active_seconds, working_seconds,
      productive_seconds: prod.productive, target_hours: emp.target_hours, days,
    }),
  };
}

export function allEmployeesSummary(q = {}) {
  const ids = db.prepare('SELECT id FROM employees WHERE active = 1 ORDER BY name').all();
  return ids.map(({ id }) => employeeSummary(id, q)).filter(Boolean);
}

export function employeeTimeline(employeeId, q = {}) {
  const emp = db.prepare('SELECT * FROM employees WHERE id = ?').get(employeeId);
  if (!emp) return [];
  const range = resolveRange(emp, q);
  const { where, params } = rangeClause(range.from, range.to);
  const catMap = categoryLookupMap();
  return db.prepare(`
    SELECT id, hostname, started_at, ended_at, active_seconds, idle_seconds,
           keystrokes, mouse_moves, foreground_app, website_domain, app_breakdown
    FROM activity_intervals WHERE employee_id = ? ${where}
    ORDER BY started_at DESC LIMIT 5000
  `).all(employeeId, ...params).map(r => {
    let breakdown = null;
    if (r.app_breakdown) {
      try {
        const parsed = JSON.parse(r.app_breakdown);
        if (Array.isArray(parsed)) breakdown = parsed;
      } catch {}
    }
    return {
      ...r,
      app_breakdown: breakdown,
      category: resolveCategory(catMap, r.foreground_app, r.website_domain),
    };
  });
}
