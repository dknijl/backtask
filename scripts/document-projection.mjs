import * as Y from "yjs";
import schema from "../native/document-codec/src/page-schema.json" with { type: "json" };

function valid(condition) {
  if (!condition) throw new Error("Unsupported document structure");
}
const escapeText = (s) => s.replaceAll("&", "&amp;").replaceAll("<", "&lt;").replaceAll(">", "&gt;");
function allowed(value, rule) {
  if (value === null) return true;
  if (Array.isArray(rule)) return rule.includes(value);
  switch (rule) {
    case "boolean":
      return typeof value === "boolean";
    case "integer":
      return Number.isSafeInteger(value) && value > 0 && value <= 1_000_000;
    case "number":
      return typeof value === "number" && Number.isFinite(value) && value > 0;
    case "widths":
      return Array.isArray(value) && value.length <= 128 && value.every((n) => allowed(n, "integer"));
    case "size":
      return (
        allowed(value, "number") ||
        (typeof value === "string" && /^(?:auto|[0-9]{1,6}(?:\.[0-9]{1,5})?(?:px|%))$/u.test(value))
      );
  }
  // These code points cannot appear in document URLs or attribute values.
  // eslint-disable-next-line no-control-regex
  if (typeof value !== "string" || value.length > 8192 || /[\u0000-\u001f\u007f]/u.test(value)) return false;
  if (rule === "text") return true;
  if (rule === "token") return /^[\w.+#-]+$/u.test(value);
  if (rule === "color") return /^[\w#-]+$/u.test(value);
  if (rule === "imageUrl" && /^[a-f\d]{8}(?:-[a-f\d]{4}){3}-[a-f\d]{12}$/iu.test(value)) return true;
  if (rule === "linkUrl" || rule === "imageUrl")
    return (
      !value.includes("\\") &&
      (/^(?:https?:\/\/|\/(?!\/))/iu.test(value) || (rule === "linkUrl" && /^(?:mailto:|#)/iu.test(value)))
    );
  return false;
}
function attributes(spec, raw) {
  valid(Object.keys(raw).every((key) => Object.hasOwn(spec.attrs, key)));
  const attrs = {};
  for (const [key, [fallback, rule]] of Object.entries(spec.attrs)) {
    if (spec.attrs[key][2] === "omit" && raw[key] === undefined) continue;
    const v = Object.hasOwn(raw, key) ? raw[key] : fallback;
    valid((v !== null || fallback === null) && allowed(v, rule));
    attrs[key] = v;
  }
  return attrs;
}
const cssColor = (value) =>
  typeof value === "string" &&
  /^(?:#(?:[\da-f]{3,4}|[\da-f]{6}|[\da-f]{8})|(?:rgb|hsl)a?\([\d .,/%]+\)|var\(--[\w-]+\))$/iu.test(value);
function special(part, attrs) {
  if (part.emoji) {
    const name = attrs[part.emoji];
    return escapeText(Object.hasOwn(schema.emoji, name) ? schema.emoji[name] : ":" + name + ":");
  }
  if (part.colorMark && (part.colorMark === "before") !== cssColor(attrs.color)) return "";
  const colors = part.cellStyle
    ? [
        ["background-color", attrs.background],
        ["color", attrs.textColor],
      ]
    : [
        ["color", attrs.color],
        ["background-color", attrs.backgroundColor],
      ];
  const style = colors
    .filter(([, v]) => cssColor(v))
    .map(([k, v]) => k + ": " + v + ";")
    .join(" ");
  return style || part.cellStyle === "always" ? ' style="' + style + '"' : "";
}
function tokens(parts, attrs) {
  return parts
    .map((part) => {
      if (typeof part === "string") return part;
      if (!Array.isArray(part)) return special(part, attrs);
      const [key, before, after, omit, literal] = part,
        value = attrs[key];
      if (value == null || value === omit) return "";
      return literal ?? before + escapeText(String(value)).replaceAll('"', "&quot;") + after;
    })
    .join("");
}
const group = (row) => (row.type === "text" ? "inline" : schema.nodes[row.type]?.group);
function childrenAllowed(rule,nodes){
  if (rule === "block+") return nodes.length > 0 && nodes.every((row) => group(row) === "block");
  if (rule === "paragraph block*")
    return nodes[0]?.type === "paragraph" && nodes.every((row) => group(row) === "block");
  if (rule === "inline*") return nodes.every((row) => group(row) === "inline");
  if (rule === "text*") return nodes.every((row) => row.type === "text" && !row.marks?.length);
  if (rule === "tableCells") return nodes.every((row) => group(row) === "tableCell");
  if (rule.endsWith("+")) return nodes.length > 0 && nodes.every((row) => row.type === rule.slice(0, -1));
  return !rule && nodes.length === 0;
}
function project(container, type, raw, depth) {
  valid(depth <= 40 && Object.hasOwn(schema.nodes, type));
  const spec = schema.nodes[type],
    attrs = attributes(spec, raw);
  const json = { type };
  if (Object.keys(spec.attrs).length) json.attrs = attrs;
  const content = [];
  let html = tokens(spec.open, attrs),
    open = [];
  function marks(next) {
    let same = 0;
    while (same < open.length && same < next.length && JSON.stringify(open[same]) === JSON.stringify(next[same]))
      same++;
    for (let i = open.length - 1; i >= same; i--) html += tokens(schema.marks[open[i].type].close, open[i].attrs ?? {});
    for (const mark of next.slice(same)) html += tokens(schema.marks[mark.type].open, mark.attrs ?? {});
    open = next;
  }
  for (const child of container.toArray()) {
    if (child instanceof Y.XmlText) {
      for (const { insert, attributes: rawMarks = {} } of child.toDelta()) {
        valid(typeof insert === "string" && Object.keys(rawMarks).every((k) => Object.hasOwn(schema.marks, k)));
        const next = schema.markOrder
          .filter((k) => Object.hasOwn(rawMarks, k))
          .map((k) => {
            const value = rawMarks[k];
            valid(value && typeof value === "object" && !Array.isArray(value));
            const a = attributes(schema.marks[k], value);
            return Object.keys(a).length ? { type: k, attrs: a } : { type: k };
          });
        marks(next);
        html += escapeText(insert);
        content.push(next.length ? { type: "text", marks: next, text: insert } : { type: "text", text: insert });
      }
    } else {
      valid(child instanceof Y.XmlElement);
      marks([]);
      const projected = project(child, child.nodeName, child.getAttributes(), depth + 1);
      html += projected.html;
      content.push(projected.json);
    }
  }
  marks([]);
  valid(childrenAllowed(spec.content, content));
  if (content.length) json.content = content;
  return { json, html: html + tokens(spec.close, attrs) };
}
export const projectBody = (fragment) => project(fragment, "doc", {}, 0);
