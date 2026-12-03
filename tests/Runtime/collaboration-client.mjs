import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { readFile, writeFile } from "node:fs/promises";
import { createRequire } from "node:module";
import { setTimeout as delay } from "node:timers/promises";

// Exercise the retained client's locked provider, wire protocol, and offline Y.Doc.
const require = createRequire(new URL("../../package.json", import.meta.url));
const { HocuspocusProvider, HocuspocusProviderWebsocket } = require("@hocuspocus/provider");
const Y = require("yjs");
const WS = createRequire(require.resolve("@hocuspocus/provider"))("ws");

const chunks = [];
for await (const chunk of process.stdin) chunks.push(chunk);
const options = JSON.parse(Buffer.concat(chunks).toString());
const active = [];

function connect(document = new Y.Doc(), origin = options.origin, observe = {}) {
  const transport = new HocuspocusProviderWebsocket({
    url: origin.replace(/^http/, "ws") + "/live/collaboration/?documentType=project_page&workspaceSlug=" + encodeURIComponent(options.slug ?? "demo-example"),
    WebSocketPolyfill: class extends WS {
      constructor(url) {
        super(url, { headers: { Cookie: options.cookie, Origin: options.origin } });
      }
    },
  });
  const provider = new HocuspocusProvider({
    websocketProvider: transport,
    name: options.page,
    document,
    token: JSON.stringify({ id: options.owner }),
    onAuthenticationFailed: () => { throw new Error("Native document authentication failed"); },
    ...observe,
  });
  provider.attach();
  active.push([provider, transport]);
  return provider;
}

async function until(check) {
  const limit = Date.now() + 12000;
  while (!check()) {
    if (Date.now() > limit) throw new Error("Timed out waiting for document synchronization");
    await delay(20);
  }
}

function titleText(document) {
  return document.getXmlFragment("title").get(0)?.get(0);
}

try {
  if (options.guestScope === "denied") {
    let denied = false;
    connect(new Y.Doc(), options.peerOrigin, {onAuthenticationFailed: () => { denied = true; }});
    await until(() => denied);
  } else if (options.guestScope === "readonly") {
    let refused = false;
    const reader = connect(new Y.Doc(), options.peerOrigin, {
      onMessage: ({message}) => {
        if (message.readVarString() === options.page && message.readVarUint() === 8 && message.readVarUint() === 0) {
          refused = true;
        }
      },
    });
    await until(() => reader.synced);
    assert.equal(reader.authorizedScope, "readonly");
    const title = titleText(reader.document);
    title.insert(title.length, " + forbidden guest write");
    await until(() => refused);
    assert.equal(reader.hasUnsyncedChanges, true);
  } else if (options.checkAccess) {
    let denied = false;
    let closed = false;
    const provider = connect(new Y.Doc(), options.origin, {
      onAuthenticationFailed: () => { denied = true; },
      onClose: () => { closed = true; },
    });
    await until(() => provider.synced);
    // Revoke access to the disposable fixture after admission to exercise an open socket.
    const archive = async (value) => {
      const command = "UPDATE projects SET archived_at=" + value + " WHERE id IN (SELECT project_id FROM project_pages WHERE page_id='" + options.page + "')";
      if (process.env.DB_CONNECTION === "sqlite") {
        const { DatabaseSync } = await import("node:sqlite");
        const db = new DatabaseSync(process.env.DB_DATABASE);
        try {
          db.exec("PRAGMA busy_timeout=5000");
          db.exec(command);
        } finally {
          db.close();
        }
      } else {
        execFileSync("psql", ["-X", "-v", "ON_ERROR_STOP=1", "-c", command]);
      }
    };
    await archive("CURRENT_TIMESTAMP");
    try {
      const title = titleText(provider.document);
      title.insert(title.length, " + forbidden");
      await until(() => closed || denied);
      connect(new Y.Doc(), options.origin, {onAuthenticationFailed: () => { denied = true; }});
      await until(() => denied);
    } finally {
      await archive("NULL");
    }
    console.log("PASS: archived project rejected a connected writer and a fresh socket");
  } else if (options.resume) {
    const offline = new Y.Doc();
    Y.applyUpdate(offline, await readFile(options.saved));
    const provider = connect(offline);
    await until(() => provider.synced && !provider.hasUnsyncedChanges);
    const observer = connect();
    await until(() => observer.synced && titleText(observer.document)?.toString().endsWith(" + received + offline"));
    console.log("PASS: offline edit joined the saved page on reconnect");
  } else {
    const left = connect();
    const right = connect(new Y.Doc(), options.peerOrigin);
    await until(() => left.synced && right.synced);
    const text = titleText(left.document);
    assert.equal(text.toString(), "Existing wiki title 🚀");
    text.insert(text.length, " + received");
    await until(() => !left.hasUnsyncedChanges && titleText(right.document)?.toString().endsWith(" + received"));
    const body = left.document.getXmlFragment("default").get(0).get(0);
    body.insert(0, "Updated ");
    await until(() => !left.hasUnsyncedChanges && right.document.getXmlFragment("default").toJSON().includes("Updated "));
    body.insert(body.length, " (saved)");
    await until(() => !left.hasUnsyncedChanges && right.document.getXmlFragment("default").toJSON().includes(" (saved)"));
    const offline = new Y.Doc();
    Y.applyUpdate(offline, Y.encodeStateAsUpdate(right.document));
    const offlineTitle = titleText(offline);
    offlineTitle.insert(offlineTitle.length, " + offline");
    await writeFile(options.saved, Y.encodeStateAsUpdate(offline));
    console.log("PASS: two authenticated Hocuspocus clients edited the restored rich body and Unicode title");
  }
} finally {
  for (const [provider, transport] of active) {
    provider.destroy();
    transport.destroy();
  }
}
