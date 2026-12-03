mod duplicate;
mod heap;
mod projection;

#[global_allocator]
static HEAP: heap::BoundedHeap = heap::BoundedHeap;

use base64::prelude::*;
use serde::{Deserialize, Serialize};
use std::io::{self, Read, Write};
use yrs::updates::decoder::Decode;
use yrs::updates::encoder::Encode;
use yrs::{
    Doc, OffsetKind, Options, ReadTxn, StateVector, Transact, Update, WriteTxn, Xml,
    XmlElementPrelim, XmlFragment, XmlTextPrelim,
};

const INPUT_LIMIT: u64 = 32 * 1024 * 1024;

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct Request {
    snapshot: Option<String>,
    #[serde(default)]
    initialize_title: Option<String>,
    initialize_body: Option<serde_json::Value>,
    #[serde(default)]
    restore_title: Option<String>,
    duplicate_title: Option<String>,
    #[serde(default)]
    asset_map: duplicate::Assets,
    #[serde(default)]
    link_map: duplicate::Links,
    #[serde(default)]
    paragraphs: Option<Vec<Vec<Run>>>,
    #[serde(default)]
    update: Option<String>,
    #[serde(default)]
    vector: Option<String>,
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct Run {
    text: String,
    mark: Option<String>,
}

#[derive(Serialize)]
struct Sync {
    snapshot: String,
    vector: String,
    diff: String,
    projection: projection::Projection,
}

fn document() -> Doc {
    Doc::with_options(Options {
        offset_kind: OffsetKind::Utf16,
        ..Options::default()
    })
}
fn sync(request: Request) -> Result<Sync, Box<dyn std::error::Error>> {
    let initial;
    let copy;
    let doc = document();
    let mut txn = doc.transact_mut();
    if let Some(body) = request.initialize_body {
        if request.snapshot.is_some() || request.update.is_some() || request.paragraphs.is_some() {
            return Err("incompatible initial document".into());
        }
        initial = duplicate::copy(
            &body,
            request.initialize_title.ok_or("missing title")?,
            &Default::default(),
            &Default::default(),
        )?;
        drop(txn);
        txn = initial.transact_mut();
    } else if let Some(title) = request.initialize_title {
        if request.snapshot.is_some() || request.update.is_some() {
            return Err("cannot initialize an existing document".into());
        }
        use yrs::types::Attrs;
        use yrs::{Any, Text};
        let fragment = txn.get_or_insert_xml_fragment("default");
        let paragraphs = request.paragraphs.unwrap_or_else(|| vec![Vec::new()]);
        for runs in paragraphs {
            let paragraph = fragment.push_back(&mut txn, XmlElementPrelim::empty("paragraph"));
            if !runs.is_empty() {
                let text = paragraph.push_back(&mut txn, XmlTextPrelim::new(""));
                for run in runs {
                    let mut attrs = Attrs::new();
                    if let Some(mark) = run.mark {
                        if mark != "bold" && mark != "italic" {
                            return Err("unsupported text mark".into());
                        }
                        attrs.insert(mark.into(), Any::Map(Default::default()));
                    }
                    let end = text.len(&txn);
                    text.insert_with_attributes(&mut txn, end, &run.text, attrs);
                }
            }
        }
        set_title(&mut txn, title);
    }
    for blob in request.snapshot.into_iter().chain(request.update) {
        let bytes = BASE64_STANDARD.decode(blob)?;
        txn.apply_update(Update::decode_v1(&bytes)?)?;
    }
    if txn.store().pending_update().is_some() || txn.store().pending_ds().is_some() {
        return Err("update depends on missing document history".into());
    }
    if let Some(title) = request.restore_title {
        if txn.get_xml_fragment("title").is_some() {
            return Err("cannot replace an existing title".into());
        }
        set_title(&mut txn, title);
    }
    if let Some(title) = request.duplicate_title {
        copy = duplicate::copy(
            &projection::project(&txn)?.json,
            title,
            &request.asset_map,
            &request.link_map,
        )?;
        drop(txn);
        txn = copy.transact_mut();
    }
    let vector = match request.vector {
        Some(input) => StateVector::decode_v1(&BASE64_STANDARD.decode(input)?)?,
        None => StateVector::default(),
    };
    Ok(Sync {
        projection: projection::project(&txn)?,
        snapshot: BASE64_STANDARD.encode(txn.encode_state_as_update_v1(&StateVector::default())),
        vector: BASE64_STANDARD.encode(txn.state_vector().encode_v1()),
        diff: BASE64_STANDARD.encode(txn.encode_state_as_update_v1(&vector)),
    })
}

fn set_title(txn: &mut yrs::TransactionMut, title: String) {
    let heading = txn
        .get_or_insert_xml_fragment("title")
        .push_back(txn, XmlElementPrelim::empty("heading"));
    heading.insert_attribute(txn, "level", 1_i32);
    if !title.is_empty() {
        heading.push_back(txn, XmlTextPrelim::new(title));
    }
}

fn run() -> Result<(), Box<dyn std::error::Error>> {
    let mut input = Vec::new();
    io::stdin().take(INPUT_LIMIT + 1).read_to_end(&mut input)?;
    if input.len() as u64 > INPUT_LIMIT {
        return Err("document input exceeds the supported size".into());
    }
    let response = sync(serde_json::from_slice(&input)?)?;
    serde_json::to_writer(io::stdout().lock(), &response)?;
    io::stdout().flush()?;
    Ok(())
}

fn main() {
    if run().is_err() {
        eprintln!("Unable to decode or synchronize this document.");
        std::process::exit(1);
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::{Value, json};

    #[test]
    fn preserves_a_tiptap_v2_page_and_produces_an_empty_diff_against_itself() {
        let source: Value =
            serde_json::from_str(include_str!("../../../tests/Runtime/fixtures/v2-page.json"))
                .unwrap();
        let request: Request =
            serde_json::from_value(json!({"snapshot":source["snapshot"]})).unwrap();
        let response = sync(request).unwrap();
        assert_eq!(
            serde_json::to_value(&response.projection).unwrap(),
            json!({
                "json":source["json"],"title":source["title"],"html":source["html"]
            })
        );
        let request: Request =
            serde_json::from_value(json!({"snapshot":response.snapshot,"vector":response.vector}))
                .unwrap();
        assert_eq!(sync(request).unwrap().diff, "AAA=");
    }

    #[test]
    fn imports_marked_paragraphs_with_utf16_text_positions() {
        let request = serde_json::from_value(json!({
            "initialize_title":"日本語", "paragraphs":[[{"text":"🚀 "},{"text":"保存","mark":"bold"}]]
        })).unwrap();
        let output = serde_json::to_value(sync(request).unwrap().projection).unwrap();
        assert_eq!(output["title"], "日本語");
        assert_eq!(
            output["html"],
            "<p class=\"editor-paragraph-block\">🚀 <strong>保存</strong></p>"
        );
        assert_eq!(
            output["json"]["content"][0]["content"][1]["marks"],
            json!([{"type":"bold"}])
        );
    }

    #[test]
    fn refuses_non_documents_and_invalid_updates() {
        for input in [json!({"snapshot":"AAA="}), json!({"snapshot":"invalid"})] {
            assert!(sync(serde_json::from_value(input).unwrap()).is_err());
        }
    }
}
