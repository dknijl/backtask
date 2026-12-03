use serde::Serialize;
use serde_json::{Map, Value, json};
use std::sync::LazyLock;
use yrs::{Any, Out, ReadTxn, Text, Xml, XmlFragment, XmlOut};

/// Project only the document nodes whose output has been checked against Plane's
/// Tiptap schema. Reject other documents in full before changing a saved page.
#[derive(Serialize)]
pub(crate) struct Projection {
    pub(crate) json: Value,
    html: String,
    title: Option<String>,
}

type Result<T> = std::result::Result<T, &'static str>;

pub(crate) fn project<T: ReadTxn>(txn: &T) -> Result<Projection> {
    let fragment = txn.get_xml_fragment("default").ok_or("missing body")?;
    let (body, html) = body_node(txn, &fragment, "doc", Map::new(), 0)?;
    let title = if let Some(fragment) = txn.get_xml_fragment("title") {
        let mut nodes = fragment.children(txn);
        let Some(XmlOut::Element(heading)) = nodes.next() else {
            return Err("invalid title");
        };
        if nodes.next().is_some() || heading.tag().as_ref() != "heading" {
            return Err("invalid title");
        }
        let mut title = String::new();
        for node in heading.children(txn) {
            let XmlOut::Text(text) = node else {
                return Err("invalid title child");
            };
            for piece in text.diff(txn, |_| ()) {
                let Out::Any(Any::String(value)) = piece.insert else {
                    return Err("unsupported title embed");
                };
                title.push_str(&value);
            }
        }
        Some(title)
    } else {
        None
    };
    Ok(Projection {
        json: body,
        html,
        title,
    })
}

static SCHEMA: LazyLock<Value> =
    LazyLock::new(|| serde_json::from_str(include_str!("page-schema.json")).unwrap());

fn escaped(text: &str) -> String {
    text.replace('&', "&amp;")
        .replace('<', "&lt;")
        .replace('>', "&gt;")
}

fn normalize(value: &Any) -> Result<Value> {
    match value {
        Any::Null => Ok(Value::Null),
        Any::Bool(b) => Ok(json!(b)),
        Any::String(s) => Ok(json!(s.as_ref())),
        Any::Number(n) => n
            .as_i64()
            .map(|n| json!(n))
            .or_else(|| n.as_f64().filter(|n| n.is_finite()).map(|n| json!(n)))
            .ok_or("invalid number"),
        Any::Array(items) => items.iter().map(normalize).collect(),
        _ => Err("unsupported attribute value"),
    }
}

fn allowed(v: &Value, rule: &Value) -> bool {
    if v.is_null() {
        return true;
    }
    if let Some(choices) = rule.as_array() {
        return choices.contains(v);
    }
    let integer = |v: &Value| v.as_u64().is_some_and(|n| n > 0 && n <= 1_000_000);
    let number = v.as_f64().is_some_and(|n| n > 0.0 && n.is_finite());
    match rule.as_str() {
        Some("boolean") => v.is_boolean(),
        Some("number") => number,
        Some("integer") => integer(v),
        Some("widths") => v
            .as_array()
            .is_some_and(|a| a.len() <= 128 && a.iter().all(integer)),
        Some("size") => {
            number
                || v.as_str().is_some_and(|s| {
                    s == "auto"
                        || s.strip_suffix("px")
                            .or_else(|| s.strip_suffix('%'))
                            .is_some_and(|n| {
                                let (i, f) =
                                    n.split_once('.').map_or((n, None), |(i, f)| (i, Some(f)));
                                !i.is_empty()
                                    && i.len() <= 6
                                    && i.bytes().all(|b| b.is_ascii_digit())
                                    && f.is_none_or(|s| {
                                        !s.is_empty()
                                            && s.len() <= 5
                                            && s.bytes().all(|b| b.is_ascii_digit())
                                    })
                            })
                })
        }
        Some(rule) => v.as_str().is_some_and(|s| {
            if s.encode_utf16().count() > 8192 || s.bytes().any(|b| b < 32 || b == 127) {
                return false;
            }
            let l = s.to_ascii_lowercase();
            match rule {
                "text" => true,
                "token" | "color" => {
                    !s.is_empty()
                        && s.bytes().all(|c| {
                            c.is_ascii_alphanumeric()
                                || b"_#-".contains(&c)
                                || rule == "token" && b".+".contains(&c)
                        })
                }
                "linkUrl" | "imageUrl" => {
                    if rule == "imageUrl"
                        && s.len() == 36
                        && s.bytes().enumerate().all(|(i, c)| {
                            if [8, 13, 18, 23].contains(&i) {
                                c == b'-'
                            } else {
                                c.is_ascii_hexdigit()
                            }
                        })
                    {
                        return true;
                    }
                    !s.contains('\\')
                        && (s.starts_with('/') && !s.starts_with("//")
                            || l.starts_with("https://")
                            || l.starts_with("http://")
                            || rule == "linkUrl"
                                && (l.starts_with("mailto:") || s.starts_with('#')))
                }
                _ => false,
            }
        }),
        None => false,
    }
}

fn attributes(spec: &Value, raw: Map<String, Value>) -> Result<Value> {
    let defaults = spec["attrs"]
        .as_object()
        .ok_or("unsupported node or mark")?;
    if raw.keys().any(|k| !defaults.contains_key(k)) {
        return Err("unsupported attributes");
    }
    let mut result = Map::new();
    for (key, description) in defaults {
        if description.get(2).and_then(Value::as_str) == Some("omit") && !raw.contains_key(key) {
            continue;
        }
        let fallback = &description[0];
        let value = raw.get(key).unwrap_or(fallback);
        if value.is_null() && !fallback.is_null() || !allowed(value, &description[1]) {
            return Err("invalid attribute");
        }
        result.insert(key.clone(), value.clone());
    }
    Ok(Value::Object(result))
}

fn css_color(value: &Value) -> Option<&str> {
    let s = value.as_str()?;
    let l = s.to_ascii_lowercase();
    let valid = if let Some(hex) = s.strip_prefix('#') {
        [3, 4, 6, 8].contains(&hex.len()) && hex.bytes().all(|c| c.is_ascii_hexdigit())
    } else if let Some(key) = l.strip_prefix("var(--").and_then(|s| s.strip_suffix(')')) {
        !key.is_empty()
            && key
                .bytes()
                .all(|c| c.is_ascii_alphanumeric() || c == b'-' || c == b'_')
    } else {
        ["rgb(", "rgba(", "hsl(", "hsla("]
            .into_iter()
            .any(|prefix| {
                l.strip_prefix(prefix)
                    .and_then(|v| v.strip_suffix(')'))
                    .is_some_and(|v| {
                        !v.is_empty()
                            && v.bytes()
                                .all(|c| c.is_ascii_digit() || b" .,/%".contains(&c))
                    })
            })
    };
    valid.then_some(s)
}
fn special(token: &Value, attrs: &Value) -> String {
    if let Some(key) = token["emoji"].as_str() {
        let name = attrs[key].as_str().unwrap_or("null");
        return SCHEMA["emoji"][name]
            .as_str()
            .map(String::from)
            .unwrap_or_else(|| format!(":{}:", escaped(name)));
    }
    let use_mark = token["colorMark"].as_str();
    if use_mark.is_some_and(|p| (p == "before") != css_color(&attrs["color"]).is_some()) {
        return String::new();
    }
    let pairs = if use_mark.is_some() {
        [("color", "color"), ("background-color", "backgroundColor")]
    } else {
        [("background-color", "background"), ("color", "textColor")]
    };
    let style = pairs
        .iter()
        .filter_map(|(prop, key)| css_color(&attrs[*key]).map(|v| format!("{prop}: {v};")))
        .collect::<Vec<_>>()
        .join(" ");
    if !style.is_empty() || token["cellStyle"] == "always" {
        format!(" style=\"{style}\"")
    } else {
        String::new()
    }
}
fn append_tokens(html: &mut String, tokens: &Value, attrs: &Value) {
    for token in tokens.as_array().unwrap() {
        if let Some(s) = token.as_str() {
            html.push_str(s);
            continue;
        }
        if token.is_object() {
            html.push_str(&special(token, attrs));
            continue;
        }
        let value = &attrs[token[0].as_str().unwrap()];
        if value.is_null() || *value == token[3] {
            continue;
        }
        if let Some(literal) = token[4].as_str() {
            html.push_str(literal);
            continue;
        }
        let text = if let Some(s) = value.as_str() {
            s.to_string()
        } else if let Some(list) = value.as_array() {
            list.iter()
                .map(Value::to_string)
                .collect::<Vec<_>>()
                .join(",")
        } else {
            value.to_string()
        };
        html.push_str(token[1].as_str().unwrap());
        html.push_str(&escaped(&text).replace('"', "&quot;"));
        html.push_str(token[2].as_str().unwrap());
    }
}
fn change_marks(html: &mut String, open: &mut Vec<Value>, next: Vec<Value>) {
    let common = open.iter().zip(&next).take_while(|(a, b)| a == b).count();
    for mark in open[common..].iter().rev() {
        append_tokens(
            html,
            &SCHEMA["marks"][mark["type"].as_str().unwrap()]["close"],
            &mark["attrs"],
        );
    }
    for mark in &next[common..] {
        append_tokens(
            html,
            &SCHEMA["marks"][mark["type"].as_str().unwrap()]["open"],
            &mark["attrs"],
        );
    }
    *open = next;
}
fn valid_children(rule: &str, nodes: &[Value]) -> bool {
    let group = |n: &Value| {
        if n["type"] == "text" {
            "inline"
        } else {
            SCHEMA["nodes"][n["type"].as_str().unwrap()]["group"]
                .as_str()
                .unwrap()
        }
    };
    match rule {
        "inline*" => nodes.iter().all(|n| group(n) == "inline"),
        "text*" => nodes
            .iter()
            .all(|n| n["type"] == "text" && n["marks"].is_null()),
        "block+" => !nodes.is_empty() && nodes.iter().all(|n| group(n) == "block"),
        "tableCells" => nodes.iter().all(|n| group(n) == "tableCell"),
        "paragraph block*" => {
            nodes.first().is_some_and(|n| n["type"] == "paragraph")
                && nodes.iter().all(|n| group(n) == "block")
        }
        "" => nodes.is_empty(),
        rule => rule
            .strip_suffix('+')
            .is_some_and(|t| !nodes.is_empty() && nodes.iter().all(|n| n["type"] == t)),
    }
}

fn body_node<T: ReadTxn, F: XmlFragment>(
    txn: &T,
    parent: &F,
    kind: &str,
    raw: Map<String, Value>,
    depth: usize,
) -> Result<(Value, String)> {
    if depth > 40 {
        return Err("document nesting limit exceeded");
    }
    let spec = &SCHEMA["nodes"][kind];
    let attrs = attributes(spec, raw)?;
    let mut json = json!({"type":kind});
    let mut html = String::new();
    let mut content = Vec::new();
    let mut open = Vec::new();
    append_tokens(&mut html, &spec["open"], &attrs);
    if spec["attrs"].as_object().is_some_and(|a| !a.is_empty()) {
        json["attrs"] = attrs.clone();
    }
    for child in parent.children(txn) {
        match child {
            XmlOut::Text(text) => {
                for piece in text.diff(txn, |_| ()) {
                    let Out::Any(Any::String(value)) = piece.insert else {
                        return Err("unsupported embed");
                    };
                    let mut node = json!({"type":"text","text":value.as_ref()});
                    let mut marks = Vec::new();
                    if let Some(raw) = piece.attributes {
                        for name in SCHEMA["markOrder"].as_array().unwrap() {
                            let name = name.as_str().unwrap();
                            if let Some(mark) = raw.get(name) {
                                let Any::Map(fields) = mark else {
                                    return Err("invalid mark");
                                };
                                let attrs = attributes(
                                    &SCHEMA["marks"][name],
                                    fields
                                        .iter()
                                        .map(|(k, v)| Ok((k.clone(), normalize(v)?)))
                                        .collect::<Result<_>>()?,
                                )?;
                                let mut data = json!({"type":name});
                                if attrs.as_object().is_some_and(|a| !a.is_empty()) {
                                    data["attrs"] = attrs;
                                }
                                marks.push(data);
                            }
                        }
                        if marks.len() != raw.len() {
                            return Err("unsupported mark");
                        }
                    }
                    if !marks.is_empty() {
                        node["marks"] = json!(marks);
                    }
                    change_marks(&mut html, &mut open, marks);
                    html.push_str(&escaped(&value));
                    content.push(node);
                }
            }
            XmlOut::Element(element) => {
                let attrs = element
                    .attributes(txn)
                    .filter(|(key, v)| {
                        !(matches!(v, Out::Any(Any::Undefined))
                            && SCHEMA["nodes"][element.tag().as_ref()]["attrs"][*key]
                                .get(2)
                                .and_then(Value::as_str)
                                == Some("omit"))
                    })
                    .map(|(key, value)| match value {
                        Out::Any(v) => Ok((key.to_owned(), normalize(&v)?)),
                        _ => Err("invalid element attribute"),
                    })
                    .collect::<Result<_>>()?;
                change_marks(&mut html, &mut open, Vec::new());
                let (node, rendered) =
                    body_node(txn, &element, element.tag().as_ref(), attrs, depth + 1)?;
                html.push_str(&rendered);
                content.push(node);
            }
            _ => return Err("unsupported child"),
        }
    }
    if !valid_children(spec["content"].as_str().unwrap(), &content) {
        return Err("invalid children");
    }
    change_marks(&mut html, &mut open, Vec::new());
    append_tokens(&mut html, &spec["close"], &attrs);
    if !content.is_empty() {
        json["content"] = Value::Array(content)
    }
    Ok((json, html))
}
