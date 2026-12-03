use serde::Deserialize;
use serde_json::{Value, json};
use std::collections::BTreeMap;
use yrs::types::Attrs;
use yrs::{
    Any, Doc, Text, Transact, WriteTxn, Xml, XmlElementPrelim, XmlElementRef, XmlFragment,
    XmlTextPrelim,
};

#[derive(Deserialize)]
pub struct Asset {
    id: String,
    url: String,
}
pub type Assets = BTreeMap<String, Asset>;
pub type Links = BTreeMap<String, String>;

fn remap(node: &mut Value, assets: &Assets) {
    if matches!(node["type"].as_str(), Some("image" | "imageComponent")) {
        let attrs = &mut node["attrs"];
        let src = attrs["src"]
            .as_str()
            .unwrap_or("")
            .split(['#', '?'])
            .next()
            .unwrap_or("")
            .trim_end_matches('/');
        if let Some(asset) = assets.get(src.rsplit('/').next().unwrap_or("")) {
            attrs["src"] = json!(asset.url);
            if attrs.get("id").is_some() {
                attrs["id"] = json!(asset.id)
            }
        }
    }
}
fn children<F: XmlFragment>(
    target: &F,
    txn: &mut yrs::TransactionMut,
    nodes: &[Value],
    assets: &Assets,
    links: &Links,
) -> Result<(), Box<dyn std::error::Error>> {
    let mut text_node = None;
    for original in nodes {
        if original["type"] == "text" {
            let text =
                text_node.get_or_insert_with(|| target.push_back(txn, XmlTextPrelim::new("")));
            let mut marks = Attrs::new();
            for m in original["marks"].as_array().into_iter().flatten() {
                let kind = m["type"].as_str().ok_or("invalid mark")?;
                let mut attrs = m.get("attrs").cloned().unwrap_or_else(|| json!({}));
                if kind == "link" {
                    if let Some(url) = attrs["href"].as_str().and_then(|href| links.get(href)) {
                        attrs["href"] = json!(url);
                    }
                }
                marks.insert(kind.into(), Any::from_json(&attrs.to_string())?);
            }
            let end = text.len(txn);
            text.insert_with_attributes(
                txn,
                end,
                original["text"].as_str().ok_or("invalid text")?,
                marks,
            );
        } else {
            text_node = None;
            let mut node = original.clone();
            remap(&mut node, assets);
            let el: XmlElementRef = target.push_back(
                txn,
                XmlElementPrelim::empty(node["type"].as_str().ok_or("invalid element")?),
            );
            for (key, value) in node["attrs"].as_object().into_iter().flatten() {
                if !value.is_null() {
                    el.insert_attribute(txn, key.as_str(), Any::from_json(&value.to_string())?);
                }
            }
            if let Some(nested) = node["content"].as_array() {
                children(&el, txn, nested, assets, links)?
            }
        }
    }
    Ok(())
}
pub fn copy(
    source: &Value,
    title: String,
    assets: &Assets,
    links: &Links,
) -> Result<Doc, Box<dyn std::error::Error>> {
    let result = super::document();
    {
        let mut txn = result.transact_mut();
        let body = txn.get_or_insert_xml_fragment("default");
        children(
            &body,
            &mut txn,
            source["content"].as_array().ok_or("missing content")?,
            assets,
            links,
        )?;
        super::set_title(&mut txn, title);
    }
    Ok(result)
}
