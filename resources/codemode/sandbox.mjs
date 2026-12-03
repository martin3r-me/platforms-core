// Code Mode Sandbox-Runner (Slice 6, #8).
//
// Läuft als Node-Subprozess, von NodeSidecarRuntime (PHP) per stdio-JSON-RPC gesteuert.
// Protokoll (zeilenweise JSON):
//   PHP → node (stdin):  {type:"run", source, limits:{timeoutMs,maxCalls}}
//                        {type:"host_result", id, ok, value|error}
//   node → PHP (stdout): {type:"host", id, method, params}   (synchrone Rückfrage)
//                        {type:"log", message}
//                        {type:"done", result, durationMs}
//                        {type:"error", message}
//
// Das Script ruft die Plattform NUR über das globale `office` (host-calls). Es hat kein
// require/process/fs im Scope (vm-Kontext) — kein Netz, kein Dateisystem. vm.timeout
// fängt reine Rechen-Runaways; die harte Wall-Clock setzt PHP durch (Prozess-Kill).

import fs from 'node:fs';
import vm from 'node:vm';

let _buf = Buffer.alloc(0);
const _tmp = Buffer.alloc(65536);

/** Blockierend die nächste JSON-Zeile von stdin lesen (null bei EOF). */
function readMessage() {
  while (true) {
    const nl = _buf.indexOf(0x0a);
    if (nl !== -1) {
      const line = _buf.subarray(0, nl).toString('utf8').trim();
      _buf = _buf.subarray(nl + 1);
      if (line === '') continue;
      try { return JSON.parse(line); } catch { continue; }
    }
    let n;
    try { n = fs.readSync(0, _tmp, 0, _tmp.length, null); }
    catch (e) { if (e && e.code === 'EAGAIN') continue; throw e; }
    if (n === 0) return null;
    _buf = Buffer.concat([_buf, _tmp.subarray(0, n)]);
  }
}

function send(obj) { fs.writeSync(1, JSON.stringify(obj) + '\n'); }

let _hostSeq = 0;

/** Synchrone Rückfrage an die PHP-Bridge: sendet host-Request, blockiert auf host_result. */
function hostCall(method, params) {
  const id = ++_hostSeq;
  send({ type: 'host', id, method, params });
  while (true) {
    const msg = readMessage();
    if (msg === null) throw new Error('Bridge geschlossen (EOF).');
    if (msg.type === 'host_result' && msg.id === id) {
      if (msg.ok === false) throw new Error(msg.error || 'Host-Fehler');
      return msg.value;
    }
    // Andere Nachrichten mitten im Host-Call sind nicht vorgesehen → ignorieren.
  }
}

const office = {
  search: (query, limit = 5) => hostCall('search', [String(query), limit]),
  call: (tool, args = {}) => hostCall('call', [String(tool), args]),
  plan: (tool, args = {}) => hostCall('plan', [String(tool), args]),
};

const toText = (x) => (typeof x === 'string' ? x : JSON.stringify(x));
const consoleShim = {
  log: (...a) => send({ type: 'log', message: a.map(toText).join(' ') }),
};
consoleShim.info = consoleShim.warn = consoleShim.error = consoleShim.log;

function main() {
  const runMsg = readMessage();
  if (!runMsg || runMsg.type !== 'run') {
    send({ type: 'error', message: 'Protokollfehler: erwartete "run".' });
    return;
  }

  const source = String(runMsg.source ?? '');
  const t0 = Date.now();

  try {
    const ctx = vm.createContext({ office, console: consoleShim });
    // IIFE, damit das Script `return <wert>` nutzen kann; der Rückgabewert ist das
    // Ergebnis von runInContext.
    //
    // BEWUSST KEIN vm.timeout: es ist rein wall-clock-basiert und würde auch die
    // legitime Wartezeit auf Host-Calls (office.* blockiert, während PHP das echte
    // Tool ausführt) mitzählen → Mehr-Call-Scripts würden fälschlich abbrechen. Die
    // harte Gesamtgrenze setzt die PHP-Seite (Wall-Clock-Deadline → Prozess-Kill),
    // die Anzahl begrenzt das Call-Budget der Bridge.
    const wrapped = '(function(){"use strict";\n' + source + '\n})()';
    const result = vm.runInContext(wrapped, ctx, { filename: 'code-mode.js' });
    send({ type: 'done', result: result === undefined ? null : result, durationMs: Date.now() - t0 });
  } catch (e) {
    send({ type: 'error', message: String(e && e.message ? e.message : e) });
  }
}

main();
