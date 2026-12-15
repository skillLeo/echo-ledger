//! Contract 2.0.0-ap (docs/API.md "Changing plan"): lower plans as well as higher ones. What the app reads (each plan's
//! `change`, `plan.next`, the request's `change` and `starts_at`), the preview before asking, and the answers to asking:
//! made (a free lower plan approved at once), `403 not_allowed`, `409 plan_change_waiting` and `422 needs_confirm`. An
//! older server has no preview (404): none, and the old flow stays.

mod common;

use std::path::PathBuf;

use serde_json::json;

use common::{MockServer, Reply, Router};
use desktop_lib::net::api::ApiClient;
use desktop_lib::net::models::{Entitlements, PlanCancelAnswer, PlanChangeAnswer, PlanChangePreview, UpgradeRequest};

const TOKEN: &str = "7|eld_TOKEN_PLACEHOLDER";

fn authed(server: &MockServer) -> ApiClient {
    common::init_tls();
    ApiClient::new(&server.base_url(), &[], Some(TOKEN.to_string())).expect("local client")
}

fn sample(name: &str) -> String {
    let path = PathBuf::from(env!("CARGO_MANIFEST_DIR")).join("../../docs/api-samples").join(format!("{name}.json"));
    std::fs::read_to_string(&path).unwrap_or_else(|e| panic!("{}: {e}", path.display()))
}

fn lower_preview() -> serde_json::Value {
    json!({"data": {
        "plan": {"key": "pro", "name": "Pro", "price_pkr": 2999, "features": ["views"], "limits": {"storage_bytes": 21474836480u64}, "change": "lower"},
        "change": "lower",
        "current": {"key": "business", "name": "Business", "expires_at": "2027-02-01T00:00:00+05:00"},
        "allowed": true, "payment": true, "starts_at": "2027-02-01T00:00:00+05:00", "waiting": null,
        "storage": {"used_bytes": 32212254720u64, "total_bytes": 21474836480u64, "over": true, "over_bytes": 10737418240u64, "addons_lost": true},
        "monthly_minutes": {"used": 820, "limit": 600, "over": true},
        "devices": {"used": 3, "limit": 5, "over": false},
        "seats": {"used": 4, "limit": 1, "over": true},
        "retention_days": {"now": 365, "new": 30, "shorter": true, "scope": "all", "recordings": 12, "bytes": 1503238553u64,
            "warn_days": 3, "trash_days": 7,
            "message": "Recordings older than 30 days will move to Trash (we tell you 3 days before). Today that is 12 recordings, 1.4 GB."},
        "needs_confirm": true,
        "features_lost": ["team", "premium_engines", 7, "live_translate"]
    }})
}

#[test]
fn each_plan_says_higher_or_lower_and_the_plan_says_what_comes_next() {
    let e: Entitlements = serde_json::from_value(json!({
        "plan": {"key": "business", "name": "Business", "expires_at": "2027-02-01T00:00:00+05:00",
            "next": {"key": "pro", "name": "Pro", "starts_at": "2027-02-01T00:00:00+05:00", "until": null}},
        "plans": [
            {"key": "free", "name": "Free", "change": "lower"},
            {"key": "pro", "name": "Pro", "change": "lower"},
            {"key": "business", "name": "Business", "change": "current"},
            {"key": "ultra", "name": "Ultra", "change": "sideways"}
        ]
    }))
    .unwrap();
    let changes: Vec<Option<&str>> = e.plans.iter().map(|p| p.change.as_deref()).collect();
    assert_eq!(changes, [Some("lower"), Some("lower"), Some("current"), None], "only current, higher or lower reach the page");
    let next = e.plan.as_ref().unwrap().next.as_ref().expect("the change waiting to start");
    assert_eq!((next.key.as_str(), next.name.as_str(), next.starts_at.as_deref()), ("pro", "Pro", Some("2027-02-01T00:00:00+05:00")));
    let wire = serde_json::to_value(&e).unwrap();
    assert_eq!(wire["plan"]["next"]["name"], "Pro");
    assert_eq!(wire["plans"][0]["change"], "lower");

    // An older server: no `change`, no `next`.
    let older: Entitlements = serde_json::from_value(json!({"plan": {"key": "pro", "name": "Pro"}, "plans": [{"key": "pro", "name": "Pro"}]})).unwrap();
    assert_eq!((older.plans[0].change.as_deref(), older.plan.as_ref().unwrap().next.is_none()), (None, true));
    // A malformed `next` is left out on its own, never the plan.
    let odd: Entitlements = serde_json::from_value(json!({"plan": {"key": "pro", "name": "Pro", "next": "soon"}})).unwrap();
    assert_eq!(odd.plan.as_ref().map(|p| (p.key.as_str(), p.next.is_none())), Some(("pro", true)));

    // The request keeps `change` and `starts_at`.
    let request: UpgradeRequest = serde_json::from_value(json!({"id": "01JF", "plan": "free", "status": "approved", "change": "lower", "starts_at": "2027-02-01T00:00:00+05:00"})).unwrap();
    assert_eq!((request.change.as_deref(), request.starts_at.as_deref()), (Some("lower"), Some("2027-02-01T00:00:00+05:00")));
}

#[test]
fn the_real_answers_read_with_the_new_parts() {
    let e: Entitlements = serde_json::from_str(&sample("entitlements")).unwrap();
    assert!(e.plans.iter().all(|p| p.change.is_some()), "every plan card of 2.0.0-ap says its change");
    let body: serde_json::Value = serde_json::from_str(&sample("plan_change")).unwrap();
    let preview: PlanChangePreview = serde_json::from_value(body["data"].clone()).unwrap();
    assert_eq!((preview.change.as_deref(), preview.allowed, preview.payment, preview.needs_confirm), (Some("higher"), Some(true), Some(true), Some(false)));
    assert_eq!(preview.plan.as_ref().map(|p| p.key.as_str()), Some("business"));
    let request: UpgradeRequest = serde_json::from_str(&sample("upgrade_request")).unwrap();
    assert_eq!(request.change.as_deref(), Some("higher"));
}

#[tokio::test]
async fn the_preview_says_what_a_lower_plan_changes_and_an_older_server_has_none() {
    let server = MockServer::start(Router::new().fixed("GET", "/api/v1/plan-change", Reply::json(200, lower_preview())));
    let preview = authed(&server).plan_change_preview("pro").await.unwrap().expect("a 2.0.0-ap server");
    assert_eq!(server.requests_to("GET", "/api/v1/plan-change")[0].query(), Some("plan=pro"));
    assert_eq!((preview.change.as_deref(), preview.needs_confirm, preview.payment), (Some("lower"), Some(true), Some(true)));
    assert_eq!(preview.starts_at.as_deref(), Some("2027-02-01T00:00:00+05:00"));
    let storage = preview.storage.as_ref().unwrap();
    assert_eq!((storage.over, storage.over_bytes, storage.total_bytes), (true, 10737418240.0, Some(21474836480.0)));
    assert!(storage.addons_lost, "the plan takes no storage add-ons");
    assert!(preview.monthly_minutes.as_ref().unwrap().over);
    assert!(preview.seats.as_ref().unwrap().over && !preview.devices.as_ref().unwrap().over);
    let keep = preview.retention_days.as_ref().unwrap();
    assert_eq!((keep.now, keep.new, keep.shorter, keep.recordings), (Some(365.0), Some(30.0), true, 12.0));
    assert!(keep.message.as_deref().unwrap().starts_with("Recordings older than 30 days"));
    assert_eq!(preview.features_lost, ["team", "premium_engines", "live_translate"], "a feature that is not a name is left out");
    assert_eq!(preview.current.as_ref().map(|c| c.name.as_str()), Some("Business"));

    // A plan the app made up is never asked about.
    assert!(authed(&server).plan_change_preview("../admin").await.is_err());
    assert_eq!(server.requests_to("GET", "/api/v1/plan-change").len(), 1);

    let older = MockServer::start(Router::new());
    assert_eq!(authed(&older).plan_change_preview("pro").await.unwrap(), None, "before 2.0.0-ap: no preview, the old flow");
}

#[tokio::test]
async fn asking_for_a_lower_plan_answers_made_not_allowed_waiting_or_needs_confirm() {
    let server = MockServer::start(Router::new().route("POST", "/api/upgrade-requests", |request, _| {
        let body = request.json();
        match (body["plan"].as_str(), body.get("confirm_retention")) {
            (Some("free"), Some(c)) if c == &json!(true) => Reply::json(201, json!({
                "id": "01JG", "plan": "free", "status": "approved", "amount_due": "Free", "payment_instructions": null,
                "change": "lower", "starts_at": "2027-02-01T00:00:00+05:00"})).into(),
            (Some("free"), _) => Reply::json(422, json!({"message": "Recordings older than 30 days will move to Trash (we tell you 3 days before). Today that is 5 recordings, 970 MB.",
                "code": "needs_confirm", "retention_days": {"now": 365, "new": 30, "shorter": true, "recordings": 5, "bytes": 1017118720u64,
                "message": "Recordings older than 30 days will move to Trash (we tell you 3 days before). Today that is 5 recordings, 970 MB."}})).into(),
            (Some("pro"), _) => Reply::json(409, json!({"message": "This workspace moves to Free on Feb 1, 2027. Write to us to change that.", "code": "plan_change_waiting",
                "plan": "free", "starts_at": "2027-02-01T00:00:00+05:00"})).into(),
            (Some("basic"), _) => Reply::json(409, json!({"message": "Pending", "code": "request_pending", "request": {"id": "01JF", "plan": "pro", "status": "pending"}})).into(),
            _ => Reply::json(403, json!({"message": "Only the workspace's owner or an admin can change its plan.", "code": "not_allowed"})).into(),
        }
    }));
    let api = authed(&server);

    match api.request_plan_change("free", false).await.unwrap() {
        PlanChangeAnswer::NeedsConfirm { message, retention_days } => {
            assert!(message.contains("5 recordings"), "{message}");
            assert_eq!(retention_days.and_then(|r| r.new), Some(30.0));
        }
        other => panic!("needs_confirm, not {other:?}"),
    }
    assert_eq!(server.requests_to("POST", "/api/upgrade-requests")[0].json(), json!({"plan": "free"}), "no confirm until the box is ticked");

    match api.request_plan_change("free", true).await.unwrap() {
        PlanChangeAnswer::Made { request } => {
            assert_eq!((request.status.as_str(), request.change.as_deref(), request.payment_instructions.as_deref()), ("approved", Some("lower"), None));
            assert_eq!(request.starts_at.as_deref(), Some("2027-02-01T00:00:00+05:00"));
        }
        other => panic!("made, not {other:?}"),
    }
    assert_eq!(server.requests_to("POST", "/api/upgrade-requests")[1].json(), json!({"plan": "free", "confirm_retention": true}));

    match api.request_plan_change("pro", false).await.unwrap() {
        PlanChangeAnswer::Waiting { plan, starts_at, message } => {
            assert_eq!((plan.as_deref(), starts_at.as_deref()), (Some("free"), Some("2027-02-01T00:00:00+05:00")));
            assert!(message.starts_with("This workspace moves to Free"), "{message}");
        }
        other => panic!("waiting, not {other:?}"),
    }

    match api.request_plan_change("ultra", false).await.unwrap() {
        PlanChangeAnswer::NotAllowed { message } => assert_eq!(message, "Only the workspace's owner or an admin can change its plan."),
        other => panic!("not_allowed, not {other:?}"),
    }

    // A request already on its way is the one to open.
    match api.request_plan_change("basic", false).await.unwrap() {
        PlanChangeAnswer::Made { request } => assert_eq!((request.id.as_str(), request.status.as_str()), ("01JF", "pending")),
        other => panic!("the pending request, not {other:?}"),
    }

    // The window reads the answers by their `result`.
    let wire = serde_json::to_value(PlanChangeAnswer::NotAllowed { message: "x".into() }).unwrap();
    assert_eq!(wire, json!({"result": "not_allowed", "message": "x"}));
    let wire = serde_json::to_value(PlanChangeAnswer::Waiting { plan: Some("free".into()), starts_at: None, message: "x".into() }).unwrap();
    assert_eq!(wire["result"], "waiting");
}

#[tokio::test]
async fn a_higher_plan_while_a_change_waits_says_so_instead_of_a_teammate_s_request() {
    let server = MockServer::start(Router::new().fixed("POST", "/api/upgrade-requests", Reply::json(409, json!({
        "message": "This workspace moves to Free on Feb 1, 2027. Write to us to change that.", "code": "plan_change_waiting",
        "plan": "free", "starts_at": "2027-02-01T00:00:00+05:00"}))));
    let refused = authed(&server).request_upgrade("ultra", None, None).await.unwrap_err().to_string();
    assert_eq!(refused, "This workspace moves to Free on Feb 1, 2027. Write to us to change that.");
}

#[tokio::test]
async fn a_change_waiting_to_start_is_cancelled_or_says_why_not() {
    let cancelled = json!({"data": {"id": "01JG", "plan": "free", "status": "declined", "reply": "Cancelled by you", "change": "lower",
        "starts_at": "2027-02-01T00:00:00+05:00", "decided_at": "2026-12-15T10:00:00+05:00"}});
    let server = MockServer::start(Router::new().fixed("POST", "/api/v1/plan-change/cancel", Reply::json(200, cancelled)));
    match authed(&server).cancel_plan_change().await.unwrap() {
        PlanCancelAnswer::Cancelled { request } => {
            assert_eq!((request.status.as_str(), request.reply.as_deref(), request.change.as_deref()), ("declined", Some("Cancelled by you"), Some("lower")));
        }
        other => panic!("cancelled, not {other:?}"),
    }
    assert_eq!(server.requests_to("POST", "/api/v1/plan-change/cancel").len(), 1);

    let refusal = |status: u16, code: &str| MockServer::start(Router::new().fixed("POST", "/api/v1/plan-change/cancel",
        Reply::json(status, json!({"message": "Server words", "code": code}))));
    assert_eq!(authed(&refusal(403, "not_allowed")).cancel_plan_change().await.unwrap(), PlanCancelAnswer::NotAllowed { message: "Server words".into() });
    assert_eq!(authed(&refusal(404, "not_found")).cancel_plan_change().await.unwrap(), PlanCancelAnswer::NoneWaiting);
    assert_eq!(authed(&refusal(409, "plan_change_started")).cancel_plan_change().await.unwrap(), PlanCancelAnswer::Started);
    // An older server has no such route: nothing waits there either.
    assert_eq!(authed(&MockServer::start(Router::new())).cancel_plan_change().await.unwrap(), PlanCancelAnswer::NoneWaiting);

    let wire = serde_json::to_value(PlanCancelAnswer::Started).unwrap();
    assert_eq!(wire, json!({"result": "started"}));
}

#[test]
fn the_server_s_urdu_for_plans_and_features_reaches_the_window() {
    let e: Entitlements = serde_json::from_value(json!({
        "features": {"views": {"enabled": false, "name": "Transcript views", "name_ur": "ٹرانسکرپٹ کے انداز", "description": "Read it.", "description_ur": "پڑھیں۔"}},
        "plans": [{"key": "pro", "name": "Pro", "description": "For one person.", "description_ur": "ایک فرد کے لیے۔", "change": "lower"},
                  {"key": "free", "name": "Free", "description_ur": 7}]
    }))
    .unwrap();
    let wire = serde_json::to_value(&e).unwrap();
    assert_eq!(wire["features"]["views"]["name_ur"], "ٹرانسکرپٹ کے انداز");
    assert_eq!(wire["features"]["views"]["description_ur"], "پڑھیں۔");
    assert_eq!(wire["plans"][0]["description_ur"], "ایک فرد کے لیے۔");
    assert!(wire["plans"][1]["description_ur"].is_null(), "anything but words is none");
}
