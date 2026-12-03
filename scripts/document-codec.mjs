#!/usr/bin/env -S node --max-old-space-size=192
import * as Y from "yjs";
import { projectBody } from "./document-projection.mjs";

function requireValid(condition) {
  if (!condition) throw new Error("Unsupported document structure");
}

function initialize(doc, title, paragraphs = [[]]) {
  const fragment = doc.getXmlFragment("default");
  for (const runs of paragraphs) {
    const paragraph = new Y.XmlElement("paragraph");
    fragment.push([paragraph]);
    if (runs.length) {
      const text = new Y.XmlText();
      paragraph.push([text]);
      for (const { text: value, mark } of runs) {
        requireValid(typeof value === "string" && (mark == null || ["bold", "italic"].includes(mark)));
        text.insert(text.length, value, mark ? { [mark]: {} } : {});
      }
    }
  }
  setTitle(doc, title);
}

function setTitle(doc, title) {
  const heading = new Y.XmlElement("heading");
  doc.getXmlFragment("title").push([heading]);
  heading.setAttribute("level", 1);
  if (title) heading.push([new Y.XmlText(title)]);
}

function cloneContent(parent, nodes, assets, links = {}) {
  let text;
  for (const { type, attrs, marks, text: runText, content } of nodes) {
    if (type === "text") {
      if (!text) {
        text = new Y.XmlText();
        parent.push([text]);
      }
      const attributes = Object.fromEntries((marks ?? []).map((mark) => {
        const attrs = { ...mark.attrs };
        if (mark.type === "link" && Object.hasOwn(links, attrs.href)) attrs.href = links[attrs.href];
        return [mark.type, attrs];
      }));
      text.insert(text.length, runText, attributes);
    } else {
      text = undefined;
      const element = new Y.XmlElement(type);
      parent.push([element]);
      const fields = { ...attrs };
      if (type === "image" || type === "imageComponent") {
        const assetId = String(fields.src ?? "")
          .split(/[?#]/u)[0]
          .split("/")
          .findLast(Boolean);
        const copy = Object.hasOwn(assets, assetId) ? assets[assetId] : null;
        if (copy) {
          fields.src = copy.url;
          if ("id" in fields) fields.id = copy.id;
        }
      }
      for (const [key, value] of Object.entries(fields)) if (value !== null) element.setAttribute(key, value);
      if (content) cloneContent(element, content, assets, links);
    }
  }
}

const b64 = (bytes) => Buffer.from(bytes).toString("base64");
function sync(input) {
  let doc = new Y.Doc();
  if (typeof input.initialize_title === "string") {
    requireValid(input.snapshot == null && input.update == null);
    if (input.initialize_body) {
      requireValid(input.initialize_body.type === "doc" && Array.isArray(input.initialize_body.content));
      cloneContent(doc.getXmlFragment("default"), input.initialize_body.content, {});
      setTitle(doc,input.initialize_title);
    } else initialize(doc, input.initialize_title, input.paragraphs);
  }
  for (const blob of [input.snapshot, input.update]) {
    if (blob != null) Y.applyUpdate(doc, Buffer.from(blob, "base64"));
  }
  requireValid(!doc.store.pendingStructs && !doc.store.pendingDs && doc.share.has("default"));
  if (typeof input.restore_title === "string") {
    requireValid(!doc.share.has("title"));
    setTitle(doc, input.restore_title);
  }
  let body = projectBody(doc.getXmlFragment("default"));
  if (typeof input.duplicate_title === "string") {
    const duplicate = new Y.Doc();
    cloneContent(duplicate.getXmlFragment("default"), body.json.content, input.asset_map ?? {}, input.link_map ?? {});
    setTitle(duplicate, input.duplicate_title);
    doc.destroy();
    doc = duplicate;
    body = projectBody(doc.getXmlFragment("default"));
  }
  let title = null;
  if (doc.share.has("title")) {
    const nodes = doc.getXmlFragment("title").toArray();
    requireValid(nodes.length === 1 && nodes[0] instanceof Y.XmlElement && nodes[0].nodeName === "heading");
    title = "";
    for (const node of nodes[0].toArray()) {
      requireValid(node instanceof Y.XmlText);
      for (const { insert } of node.toDelta()) {
        requireValid(typeof insert === "string");
        title += insert;
      }
    }
  }
  const vector = input.vector == null ? undefined : Buffer.from(input.vector, "base64");
  return {
    snapshot: b64(Y.encodeStateAsUpdate(doc)),
    vector: b64(Y.encodeStateVector(doc)),
    diff: b64(Y.encodeStateAsUpdate(doc, vector)),
    projection: { html: body.html, json: body.json, title },
  };
}

try {
  const chunks = [];
  let length = 0;
  for await (const chunk of process.stdin) {
    length += chunk.length;
    requireValid(length <= 32 * 1024 * 1024);
    chunks.push(chunk);
  }
  process.stdout.write(JSON.stringify(sync(JSON.parse(Buffer.concat(chunks).toString()))));
} catch {
  process.stderr.write("Unable to decode or synchronize this document.\n");
  process.exitCode = 1;
}
