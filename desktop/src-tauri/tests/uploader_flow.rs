//! End-to-end behaviour of the resumable chunk uploader against a scripted server: chunk boundaries, checksums,
//! resume after a partial upload, retry and back-off, permanent versus transient failures, and the artifacts it
//! declares.

mod common;

use std::collections::BTreeMap;
use std::path::{Path, PathBuf};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use serde_json::{Value, json};

use common::{Action, MockServer, Reply, Router, fixture, pseudo_random_bytes, sha256_hex};
use desktop_lib::error::AppError;
use desktop_lib::net::api::ApiClient;
use desktop_lib::net::models::{SegmentDto, ServerConfig, UsageReport};
use desktop_lib::net::uploader::{
    AfterAttempt, CallEnd, DELETED_THERE, DiscardQueue, EndQueue, NOT_THERE, PendingUpload, StreamingCheckpoints, UNVERIFIABLE, UploadItem, UploadOutcome, UploadQueue,
    UploadSlot, UploadTiming, UsageQueue, after_attempt, delete_local_audio, drain_discards, drain_ends, drain_usage,
    effective_ended_at, file_sha256, finish_report, flac_stream_info, is_final_failure, keep_checkpoint, missing_chunks, mime_for,
    plan_chunks, recover_checkpoints, states, upload, upload_percent, upload_with, use_case,
};

const SESSION_ID: &str = "01JB8QA0M1X2C3V4B5N6M7K8J9";

// ---- Scripted server -------------------------------------------------------------------------------------------

struct Slot {
    role: &'static str,
    size: u64,
    already_received: Vec<u64>,
    status: &'static str,
}

impl Slot {
    fn fresh(role: &'static str, size: u64) -> Self {
        Self {
            role,
            size,
            already_received: vec![],
            status: "pending",
        }
    }
}

/// `(index, attempt starting at 1)` -> a reply that replaces normal handling, e.g. an injected failure.
type Inject = Arc<dyn Fn(u64, usize) -> Option<Reply> + Send + Sync>;
type Stored = Arc<Mutex<BTreeMap<(String, u64), Vec<u8>>>>;
/// `(request, nth call)` -> reply, for the session routes.
type Handler = Arc<dyn Fn(&common::Recorded, usize) -> Reply + Send + Sync>;
/// `(role, nth call)` -> the upload status `GET /api/recordings/{id}` reports.
type StatusFn = Arc<dyn Fn(&str, usize) -> &'static str + Send + Sync>;
/// `(role, nth call)` -> the answer to `complete`.
type CompleteFn = Arc<dyn Fn(&str, usize) -> Reply + Send + Sync>;

/// The open session the finish tests attach their artifacts to.
const OPEN_ID: &str = "01JB8QA0M1X2C3V4B5N6M7K8J9";

struct Flow {
    config: Value,
    chunk_size: u64,
    slots: Vec<Slot>,
    inject: Inject,
    session_reply: Option<Reply>,
    session_route: Option<Handler>,
    finish_route: Option<Handler>,
    config_reply: Option<Reply>,
    transcript_reply: Reply,
    status: StatusFn,
    complete: CompleteFn,
}

impl Flow {
    fn new(chunk_size: u64, slots: Vec<Slot>) -> Self {
        Self {
            config: fixture("config.json"),
            chunk_size,
            slots,
            inject: Arc::new(|_, _| None),
            session_reply: None,
            session_route: None,
            finish_route: None,
            config_reply: None,
            transcript_reply: Reply::json(201, fixture("transcript.json")),
            status: Arc::new(|_, _| "ready"),
            complete: Arc::new(|_, _| Reply::json(202, json!({"status": "assembling"}))),
        }
    }

    fn inject(mut self, f: impl Fn(u64, usize) -> Option<Reply> + Send + Sync + 'static) -> Self {
        self.inject = Arc::new(f);
        self
    }

    fn status(mut self, f: impl Fn(&str, usize) -> &'static str + Send + Sync + 'static) -> Self {
        self.status = Arc::new(f);
        self
    }

    fn complete(mut self, f: impl Fn(&str, usize) -> Reply + Send + Sync + 'static) -> Self {
        self.complete = Arc::new(f);
        self
    }

    fn sessions(mut self, f: impl Fn(&common::Recorded, usize) -> Reply + Send + Sync + 'static) -> Self {
        self.session_route = Some(Arc::new(f));
        self
    }

    fn finish(mut self, f: impl Fn(&common::Recorded, usize) -> Reply + Send + Sync + 'static) -> Self {
        self.finish_route = Some(Arc::new(f));
        self
    }

    fn v1_1(mut self) -> Self {
        self.config["api_version"] = json!("1.1");
        self
    }

    fn start(self) -> (MockServer, Stored) {
        let stored: Stored = Arc::new(Mutex::new(BTreeMap::new()));
        let total = |size: u64| size.div_ceil(self.chunk_size);
        let recordings: Vec<Value> = self
            .slots
            .iter()
            .map(|s| {
                json!({"id": format!("REC-{}", s.role), "role": s.role,
                       "upload": {"chunk_size_bytes": self.chunk_size, "total_chunks": total(s.size), "received_chunks": s.already_received, "status": s.status}})
            })
            .collect();
        let mut session = fixture("session_created.json");
        session["recordings"] = Value::Array(recordings);

        let config_reply = self
            .config_reply
            .clone()
            .unwrap_or_else(|| Reply::json(200, self.config.clone()));
        let session_reply = self
            .session_reply
            .clone()
            .unwrap_or_else(|| Reply::json(201, session.clone()));
        let sessions: Handler = self
            .session_route
            .clone()
            .unwrap_or_else(|| Arc::new(move |_, _| session_reply.clone()));
        let finished = Reply::json(200, session);
        let finish: Handler = self
            .finish_route
            .clone()
            .unwrap_or_else(|| Arc::new(move |_, _| finished.clone()));
        let mut router = Router::new()
            .fixed("GET", "/api/config", config_reply)
            .route("POST", "/api/sessions", move |r, n| sessions(r, n).into())
            .route(
                "POST",
                &format!("/api/sessions/{OPEN_ID}/finish"),
                move |r, n| finish(r, n).into(),
            )
            .fixed(
                "POST",
                &format!("/api/sessions/{SESSION_ID}/transcripts"),
                self.transcript_reply.clone(),
            );

        for slot in &self.slots {
            let id = format!("REC-{}", slot.role);
            let (baseline, total_chunks, status) =
                (slot.already_received.clone(), total(slot.size), "uploading");
            let show_store = stored.clone();
            let (stored, inject) = (stored.clone(), self.inject.clone());
            let attempts: Arc<Mutex<BTreeMap<u64, usize>>> = Arc::new(Mutex::new(BTreeMap::new()));
            let chunk_id = id.clone();
            router = router.route("POST", &format!("/api/recordings/{id}/chunks"), move |request, _| {
                let index: u64 = request.header("upload-chunk-index").and_then(|v| v.parse().ok()).expect("Upload-Chunk-Index header");
                let attempt = {
                    let mut map = attempts.lock().unwrap();
                    let n = map.entry(index).or_insert(0);
                    *n += 1;
                    *n
                };
                if let Some(reply) = inject(index, attempt) {
                    return reply.into();
                }
                if request.header("upload-chunk-sha256") != Some(sha256_hex(&request.body).as_str()) {
                    return Reply::json(422, json!({"message": "The chunk checksum does not match."})).into();
                }
                let mut store = stored.lock().unwrap();
                store.insert((chunk_id.clone(), index), request.body.clone());
                let mut received: Vec<u64> = baseline.clone();
                received.extend(store.keys().filter(|(rec, _)| *rec == chunk_id).map(|(_, i)| *i));
                received.sort_unstable();
                received.dedup();
                Reply::json(200, json!({"received_chunks": received, "total_chunks": total_chunks, "status": status})).into()
            });
            let (complete, role) = (self.complete.clone(), slot.role);
            router = router.route(
                "POST",
                &format!("/api/recordings/{id}/complete"),
                move |_, n| complete(role, n).into(),
            );
            let (status, chunk_size, total_chunks) = (self.status.clone(), self.chunk_size, total(slot.size));
            let (show_id, show_baseline) = (id.clone(), slot.already_received.clone());
            router = router.route("GET", &format!("/api/recordings/{id}"), move |_, n| {
                let state = status(role, n);
                let received: Vec<u64> = match state {
                    "failed" => vec![],
                    "ready" | "assembling" => (0..total_chunks).collect(),
                    _ => {
                        let store = show_store.lock().unwrap();
                        let mut got = show_baseline.clone();
                        got.extend(store.keys().filter(|(rec, _)| *rec == show_id).map(|(_, i)| *i));
                        got.sort_unstable();
                        got.dedup();
                        got
                    }
                };
                let error = (state == "failed").then_some("The uploaded file did not match its checksum. Send it again.");
                Reply::json(200, json!({"id": show_id, "role": role, "upload": {"chunk_size_bytes": chunk_size, "total_chunks": total_chunks, "received_chunks": received, "status": state, "error": error}})).into()
            });
        }
        (MockServer::start(router), stored)
    }
}

// ---- Fixtures --------------------------------------------------------------------------------------------------

fn write_file(dir: &Path, name: &str, len: usize, seed: u64) -> PathBuf {
    let path = dir.join(name);
    std::fs::write(&path, pseudo_random_bytes(len, seed)).unwrap();
    path
}

fn pending(dir: &Path, primary: PathBuf) -> PendingUpload {
    PendingUpload {
        client_ref: "3f2b6c1e-8d4a-4d3e-9a51-2c7f0e9b1a22".into(),
        source_app: "whatsapp".into(),
        client_id: None,
        started_at: "2026-10-24T09:00:00+00:00".into(),
        ended_at: "2026-10-24T09:42:10+00:00".into(),
        duration_ms: 2_530_000,
        dir: dir.to_path_buf(),
        primary,
        primary_channels: 2,
        mic_wav: None,
        system_wav: None,
        live_segments: vec![],
        live_provider: None,
        attempts: 0,
        last_error: None,
        ..PendingUpload::default()
    }
}

fn api(server: &MockServer) -> ApiClient {
    ApiClient::new(&server.base_url(), &[], Some("tok".into())).unwrap()
}

fn chunk_requests(server: &MockServer, role: &str) -> Vec<common::Recorded> {
    server.requests_to("POST", &format!("/api/recordings/REC-{role}/chunks"))
}

fn index_of(r: &common::Recorded) -> u64 {
    r.header("upload-chunk-index").unwrap().parse().unwrap()
}

/// The validation `SessionController@store` applies to a session request (docs/API.md and the Laravel rules).
fn assert_acceptable_to_the_server(request: &Value, accepted_mimes: &[&str]) {
    assert!(
        request["client_ref"]
            .as_str()
            .is_some_and(|s| !s.is_empty() && s.len() <= 64)
    );
    assert!(
        [
            "whatsapp",
            "whatsapp_business",
            "google_meet",
            "zoom",
            "voice_note",
            "other"
        ]
        .contains(&request["source_app"].as_str().unwrap())
    );
    assert!(request["duration_ms"].as_u64().unwrap() <= 86_400_000);
    assert!(request["ended_at"].as_str().unwrap() >= request["started_at"].as_str().unwrap());
    let artifacts = request["artifacts"].as_array().unwrap();
    assert!((1..=3).contains(&artifacts.len()));
    let roles: Vec<&str> = artifacts
        .iter()
        .map(|a| a["role"].as_str().unwrap())
        .collect();
    assert!(roles.contains(&"primary"));
    let mut unique = roles.clone();
    unique.sort_unstable();
    unique.dedup();
    assert_eq!(unique.len(), roles.len(), "roles must be unique");
    for a in artifacts {
        assert!(["primary", "channel_1", "channel_2"].contains(&a["role"].as_str().unwrap()));
        assert!(
            accepted_mimes.contains(&a["mime"].as_str().unwrap()),
            "mime {} not accepted",
            a["mime"]
        );
        assert!((1..=2).contains(&a["channels"].as_u64().unwrap()));
        assert!(
            a["sample_rate"].is_null()
                || (8_000..=192_000).contains(&a["sample_rate"].as_u64().unwrap())
        );
        assert!(a["size_bytes"].as_u64().unwrap() >= 1);
        let sha = a["sha256"].as_str().unwrap();
        assert!(
            sha.len() == 64 && sha.chars().all(|c| c.is_ascii_hexdigit()),
            "sha256 {sha}"
        );
    }
}

const ACCEPTED: [&str; 10] = [
    "audio/ogg",
    "audio/opus",
    "audio/flac",
    "audio/wav",
    "audio/x-wav",
    "audio/mpeg",
    "audio/mp4",
    "audio/aac",
    "audio/webm",
    "audio/amr",
];

// ---- Pure planning helpers -------------------------------------------------------------------------------------

#[test]
fn a_voice_note_is_transcribed_as_one_voice_and_record_now_s_recording_as_several_speakers() {
    assert_eq!(use_case("voice_note"), "voice_note");
    // REC-02: Record now with no meeting on is a recording in the room (Source `other`): its speakers are told apart.
    assert_eq!(use_case(desktop_lib::call_guard::IN_PERSON_SOURCE), "final_transcript");
    assert_eq!(use_case("zoom"), "final_transcript");
}

#[test]
fn chunk_plans_cover_every_byte_exactly_once() {
    for chunk in [1u64, 2, 3, 7, 100, 1_000, 5_242_880] {
        for size in [
            1u64, 2, 3, 99, 100, 101, 999, 1_000, 1_001, 4_999, 5_242_879, 5_242_880, 5_242_881,
            15_728_641,
        ] {
            if size / chunk > 200_000 {
                continue;
            }
            let plan = plan_chunks(size, chunk);
            assert_eq!(
                plan.len() as u64,
                size.div_ceil(chunk),
                "size {size} chunk {chunk}"
            );
            assert_eq!(plan.iter().map(|(_, len)| len).sum::<u64>(), size);
            let mut expected_offset = 0;
            for (i, (offset, len)) in plan.iter().enumerate() {
                assert_eq!(*offset, expected_offset, "contiguous at chunk {i}");
                assert!(*len >= 1 && *len <= chunk);
                if i + 1 < plan.len() {
                    assert_eq!(*len, chunk, "only the last chunk may be short");
                }
                expected_offset += len;
            }
        }
    }
}

#[test]
fn chunk_plan_edge_cases() {
    assert_eq!(plan_chunks(1, 5_242_880), vec![(0, 1)]);
    assert_eq!(plan_chunks(5_242_880, 5_242_880), vec![(0, 5_242_880)]);
    assert_eq!(
        plan_chunks(5_242_881, 5_242_880),
        vec![(0, 5_242_880), (5_242_880, 1)]
    );
    assert!(plan_chunks(0, 0).is_empty());
    assert_eq!(plan_chunks(u64::MAX, u64::MAX), vec![(0, u64::MAX)]);
    assert_eq!(plan_chunks(u64::MAX - 1, u64::MAX), vec![(0, u64::MAX - 1)]);
}

#[test]
fn missing_chunk_calculation_ignores_duplicates_order_and_out_of_range_entries() {
    assert_eq!(missing_chunks(5, &[]), vec![0, 1, 2, 3, 4]);
    assert_eq!(missing_chunks(5, &[4, 0, 0, 2, 2]), vec![1, 3]);
    assert_eq!(missing_chunks(3, &[0, 1, 2, 9, 10]), Vec::<u64>::new());
    assert_eq!(missing_chunks(0, &[0]), Vec::<u64>::new());
    assert_eq!(missing_chunks(3, &[7]), vec![0, 1, 2]);
}

#[test]
fn file_hashes_are_correct_across_the_read_buffer_boundaries() {
    let dir = tempfile::tempdir().unwrap();
    let mib = 1usize << 20;
    for len in [0usize, 1, 63, 64, 65, mib - 1, mib, mib + 1, 3 * mib + 5] {
        let path = write_file(dir.path(), &format!("f{len}.bin"), len, len as u64 + 1);
        let bytes = std::fs::read(&path).unwrap();
        let (hash, size) = file_sha256(&path).unwrap();
        assert_eq!(size, len as u64);
        assert_eq!(hash, sha256_hex(&bytes), "{len} bytes");
        assert_eq!(hash.len(), 64);
        assert!(
            hash.chars().all(|c| matches!(c, '0'..='9' | 'a'..='f')),
            "lower-case hex"
        );
    }
    assert_eq!(
        file_sha256(&dir.path().join("f0.bin")).unwrap().0,
        "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855"
    );
    assert!(file_sha256(&dir.path().join("absent.bin")).is_err());
}

// ---- Happy path ------------------------------------------------------------------------------------------------

#[tokio::test]
async fn a_recording_is_uploaded_in_order_in_correct_chunks_with_correct_checksums() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 2_500, 1);
    let bytes = std::fs::read(&primary).unwrap();
    let (server, stored) = Flow::new(1_000, vec![Slot::fresh("primary", 2_500)]).start();

    let session_id = upload(&api(&server), &pending(dir.path(), primary))
        .await
        .unwrap();
    assert_eq!(session_id, SESSION_ID);

    let chunks = chunk_requests(&server, "primary");
    assert_eq!(chunks.iter().map(index_of).collect::<Vec<_>>(), [0, 1, 2]);
    assert_eq!(
        chunks.iter().map(|c| c.body.len()).collect::<Vec<_>>(),
        [1_000, 1_000, 500]
    );
    for (i, chunk) in chunks.iter().enumerate() {
        assert_eq!(
            chunk.header("upload-chunk-sha256"),
            Some(sha256_hex(&bytes[i * 1_000..(i * 1_000 + chunk.body.len())]).as_str())
        );
        assert_eq!(
            chunk.header("content-type"),
            Some("application/octet-stream")
        );
        assert_eq!(chunk.header("authorization"), Some("Bearer tok"));
    }
    let rebuilt: Vec<u8> = stored.lock().unwrap().values().flatten().copied().collect();
    assert_eq!(
        rebuilt, bytes,
        "the server reassembles exactly the file on disk"
    );

    // Order of calls: config, session, chunks, complete, then the status check that confirms the server
    // assembled the file (complete answered `assembling`; the audio is kept until the recording is `ready`).
    let all = server.requests();
    let order: Vec<String> = all
        .iter()
        .map(|r| format!("{} {}", r.method, r.path()))
        .collect();
    assert_eq!(order.first().unwrap(), "GET /api/config");
    assert_eq!(order[1], "POST /api/sessions");
    assert_eq!(
        order[order.len() - 2..],
        [
            "POST /api/recordings/REC-primary/complete",
            "GET /api/recordings/REC-primary"
        ]
    );
    assert_eq!(
        server
            .requests_to("POST", "/api/recordings/REC-primary/complete")
            .len(),
        1
    );
}

#[tokio::test]
async fn the_session_request_declares_the_file_it_is_about_to_send() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 4_321, 2);
    let (hash, size) = file_sha256(&primary).unwrap();
    let (server, _) = Flow::new(5_000, vec![Slot::fresh("primary", 4_321)]).start();
    upload(&api(&server), &pending(dir.path(), primary))
        .await
        .unwrap();

    let request = server.requests_to("POST", "/api/sessions")[0].json();
    assert_acceptable_to_the_server(&request, &ACCEPTED);
    assert_eq!(
        request["client_ref"],
        "3f2b6c1e-8d4a-4d3e-9a51-2c7f0e9b1a22"
    );
    assert_eq!(request["source_app"], "whatsapp");
    assert_eq!(request["started_at"], "2026-10-24T09:00:00+00:00");
    assert_eq!(request["ended_at"], "2026-10-24T09:42:10+00:00");
    assert_eq!(request["duration_ms"], 2_530_000);
    let a = &request["artifacts"][0];
    assert_eq!(
        (a["role"].as_str(), a["mime"].as_str(), a["codec"].as_str()),
        (Some("primary"), Some("audio/flac"), Some("flac"))
    );
    assert_eq!(
        (
            a["channels"].as_u64(),
            a["sample_rate"].as_u64(),
            a["size_bytes"].as_u64(),
            a["duration_ms"].as_u64()
        ),
        (Some(2), Some(16_000), Some(size), Some(2_530_000))
    );
    assert_eq!(a["sha256"], hash.as_str());
}

#[tokio::test]
async fn record_now_s_recording_in_the_room_is_created_in_person_and_anything_else_without_the_key() {
    // Contract 2.0.0-ag (REC-02): "recording_mode": "in_person" asks the server to separate the speakers of its one
    // channel; absent is null, and an older server ignores the key (it still answers 201).
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 4_321, 3);
    let room = PendingUpload {
        source_app: desktop_lib::call_guard::IN_PERSON_SOURCE.into(),
        primary_channels: 1,
        recording_mode: Some("in_person".into()),
        ..pending(dir.path(), primary.clone())
    };
    let (server, _) = Flow::new(5_000, vec![Slot::fresh("primary", 4_321)]).start();
    upload(&api(&server), &room).await.unwrap();
    let request = server.requests_to("POST", "/api/sessions")[0].json();
    assert_acceptable_to_the_server(&request, &ACCEPTED);
    assert_eq!((request["source_app"].as_str(), request["recording_mode"].as_str()), (Some("other"), Some("in_person")));

    let (server, _) = Flow::new(5_000, vec![Slot::fresh("primary", 4_321)]).start();
    upload(&api(&server), &pending(dir.path(), primary)).await.unwrap();
    let request = server.requests_to("POST", "/api/sessions")[0].json();
    assert!(request.get("recording_mode").is_none(), "a call sends no key: {request}");
}

/// Contract 2.0.0-dt: who picked the project for this one recording is said, on both ways a recording gets there; the project
/// this computer puts everything in says nothing, and neither does one the recording was filed in since.
#[tokio::test]
async fn the_server_hears_that_a_person_picked_the_project_and_nothing_when_it_was_filed_by_itself() {
    let one = || json!([{"id": "REC-primary", "role": "primary", "upload": {"chunk_size_bytes": 1000, "total_chunks": 1, "received_chunks": [], "status": "pending"}}]);
    // Contract 2.0.0-dv: a null that is picked keeps a contact who called and every rule from filing it. Picked is "No project", and
    // a project that is gone since.
    for (client, picked, none, says) in [
        (Some("ACME"), Some("ACME"), false, true),
        (Some("ACME"), None, false, false),
        (Some("JAMES"), Some("ACME"), false, false),
        (Some("JAMES"), None, true, false),
        (None, Some("ACME"), false, true),
        (None, None, true, true),
        (None, None, false, false),
    ] {
        for open in [false, true] {
            let dir = tempfile::tempdir().unwrap();
            let flow = Flow::new(1_000, vec![Slot::fresh("primary", 600)]).v1_1().finish(move |_, _| {
                let mut s = fixture("session_created.json");
                s["recordings"] = one();
                Reply::json(200, s)
            });
            let config = config_of(&flow.config);
            let (server, _) = flow.start();
            let mut item = recorded_call(dir.path(), 600);
            item.server_session_id = open.then(|| OPEN_ID.to_string());
            (item.client_id, item.picked_client, item.picked_none) = (client.map(Into::into), picked.map(Into::into), none);
            // As it lies in the queue between two tries.
            item = serde_json::from_value(serde_json::to_value(&item).unwrap()).unwrap();
            assert!(attempt(&server, &config, &mut item).await.0.is_ok());
            let way = if open { format!("/api/sessions/{OPEN_ID}/finish") } else { "/api/sessions".to_string() };
            let body = server.requests_to("POST", &way)[0].json();
            assert_eq!(body.get("client_picked"), says.then_some(&Value::Bool(true)), "{client:?} {picked:?} {none} {way}");
            assert_eq!(body["client_id"].as_str(), client);
            assert!(body.as_object().unwrap().contains_key("client_id"), "the mark says nothing without it");
        }
    }
    // One that an older app left in the queue: nobody knows who chose its project.
    let mut older = serde_json::to_value(PendingUpload { client_id: Some("ACME".into()), ..PendingUpload::default() }).unwrap();
    older.as_object_mut().unwrap().retain(|key, _| !key.starts_with("picked_"));
    let older = serde_json::from_value::<PendingUpload>(older).unwrap();
    assert_eq!((older.picked_client, older.picked_none), (None, false));
}

#[tokio::test]
async fn a_file_that_is_an_exact_multiple_of_the_chunk_size_has_no_empty_trailing_chunk() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 3_000, 3);
    let (server, _) = Flow::new(1_000, vec![Slot::fresh("primary", 3_000)]).start();
    upload(&api(&server), &pending(dir.path(), primary))
        .await
        .unwrap();
    let sizes: Vec<usize> = chunk_requests(&server, "primary")
        .iter()
        .map(|c| c.body.len())
        .collect();
    assert_eq!(sizes, [1_000, 1_000, 1_000]);
}

#[tokio::test]
async fn files_smaller_than_one_chunk_are_sent_whole_in_a_single_request() {
    for len in [1usize, 17, 999] {
        let dir = tempfile::tempdir().unwrap();
        let primary = write_file(dir.path(), "recording.flac", len, 4);
        let bytes = std::fs::read(&primary).unwrap();
        let (server, _) = Flow::new(5_242_880, vec![Slot::fresh("primary", len as u64)]).start();
        upload(&api(&server), &pending(dir.path(), primary))
            .await
            .unwrap();
        let chunks = chunk_requests(&server, "primary");
        assert_eq!(chunks.len(), 1, "{len} bytes");
        assert_eq!(chunks[0].body, bytes);
    }
}

// ---- Resume ----------------------------------------------------------------------------------------------------

#[tokio::test]
async fn a_partially_uploaded_recording_resumes_with_only_the_missing_chunks() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 4_200, 5);
    let bytes = std::fs::read(&primary).unwrap();
    let mut slot = Slot::fresh("primary", 4_200);
    slot.already_received = vec![0, 2, 4];
    slot.status = "uploading";
    let (server, stored) = Flow::new(1_000, vec![slot]).start();

    upload(&api(&server), &pending(dir.path(), primary))
        .await
        .unwrap();

    let chunks = chunk_requests(&server, "primary");
    assert_eq!(
        chunks.iter().map(index_of).collect::<Vec<_>>(),
        [1, 3],
        "chunks 0, 2 and 4 are already on the server"
    );
    assert_eq!(chunks[0].body, bytes[1_000..2_000]);
    assert_eq!(chunks[1].body, bytes[3_000..4_000]);
    assert_eq!(stored.lock().unwrap().len(), 2);
    assert_eq!(
        server
            .requests_to("POST", "/api/recordings/REC-primary/complete")
            .len(),
        1
    );
}

#[tokio::test]
async fn when_every_chunk_is_already_there_only_the_completion_call_is_made() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 2_000, 6);
    let mut slot = Slot::fresh("primary", 2_000);
    slot.already_received = vec![0, 1];
    slot.status = "uploading";
    let (server, _) = Flow::new(1_000, vec![slot]).start();
    upload(&api(&server), &pending(dir.path(), primary))
        .await
        .unwrap();
    assert!(chunk_requests(&server, "primary").is_empty());
    assert_eq!(
        server
            .requests_to("POST", "/api/recordings/REC-primary/complete")
            .len(),
        1
    );
}

#[tokio::test]
async fn recordings_the_server_already_assembled_are_left_alone() {
    for status in ["ready", "assembling"] {
        let dir = tempfile::tempdir().unwrap();
        let primary = write_file(dir.path(), "recording.flac", 2_000, 7);
        let mut slot = Slot::fresh("primary", 2_000);
        slot.already_received = vec![0, 1];
        slot.status = status;
        let (server, _) = Flow::new(1_000, vec![slot]).start();
        let id = upload(&api(&server), &pending(dir.path(), primary))
            .await
            .unwrap();
        assert_eq!(id, SESSION_ID);
        assert!(chunk_requests(&server, "primary").is_empty(), "{status}");
        assert!(
            server
                .requests_to("POST", "/api/recordings/REC-primary/complete")
                .is_empty(),
            "{status}"
        );
    }
}

// ---- Retry, back-off and permanent failures --------------------------------------------------------------------

#[tokio::test]
async fn a_transient_server_error_is_retried_and_the_upload_still_succeeds() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 2_000, 8);
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_000)]).inject(|index, attempt| {
        (index == 1 && attempt == 1)
            .then(|| Reply::json(503, json!({"message": "Service Unavailable"})))
    });
    let (server, stored) = flow.start();
    upload(&api(&server), &pending(dir.path(), primary))
        .await
        .unwrap();

    let chunks = chunk_requests(&server, "primary");
    let attempts_for_1: Vec<_> = chunks.iter().filter(|c| index_of(c) == 1).collect();
    assert_eq!(attempts_for_1.len(), 2);
    assert!(
        attempts_for_1[1].received_at - attempts_for_1[0].received_at
            >= Duration::from_millis(1_800),
        "the retry must wait before resending"
    );
    assert_eq!(stored.lock().unwrap().len(), 2);
}

#[tokio::test]
async fn retries_back_off_exponentially_and_succeed_on_the_fourth_attempt() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 500, 9);
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 500)]).inject(|_, attempt| {
        (attempt <= 3).then(|| Reply::json(502, json!({"message": "Bad Gateway"})))
    });
    let (server, _) = flow.start();
    upload(&api(&server), &pending(dir.path(), primary))
        .await
        .unwrap();

    let chunks = chunk_requests(&server, "primary");
    assert_eq!(chunks.len(), 4);
    let gaps: Vec<f64> = chunks
        .windows(2)
        .map(|w| (w[1].received_at - w[0].received_at).as_secs_f64())
        .collect();
    assert!(
        gaps[0] >= 1.9 && gaps[0] < 4.0,
        "first back-off {:.2}s",
        gaps[0]
    );
    assert!(
        gaps[1] >= 3.9 && gaps[1] < 7.0,
        "second back-off {:.2}s",
        gaps[1]
    );
    assert!(
        gaps[2] >= 7.9 && gaps[2] < 13.0,
        "third back-off {:.2}s",
        gaps[2]
    );
}

#[tokio::test]
async fn a_chunk_that_keeps_failing_is_given_up_on_after_three_retries() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 500, 10);
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 500)])
        .inject(|_, _| Some(Reply::json(503, json!({"message": "Service Unavailable"}))));
    let (server, _) = flow.start();
    let result = upload(&api(&server), &pending(dir.path(), primary)).await;
    match result {
        Err(AppError::Server {
            status: 503,
            message,
            ..
        }) => assert_eq!(message, "Service Unavailable"),
        other => panic!("expected the 503 to surface, got {other:?}"),
    }
    assert_eq!(
        chunk_requests(&server, "primary").len(),
        4,
        "one attempt plus three retries"
    );
    assert!(
        server
            .requests_to("POST", "/api/recordings/REC-primary/complete")
            .is_empty(),
        "an incomplete upload must not be completed"
    );
}

async fn permanent_failure_is_sent_once(status: u16, message: &str) {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 500, 11);
    let body = json!({"message": message});
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 500)])
        .inject(move |_, _| Some(Reply::json(status, body.clone())));
    let (server, _) = flow.start();
    let started = std::time::Instant::now();
    let result = upload(&api(&server), &pending(dir.path(), primary)).await;
    assert!(
        matches!(result, Err(AppError::Server { status: s, .. }) if s == status),
        "{result:?}"
    );
    let attempts = chunk_requests(&server, "primary").len();
    assert_eq!(
        attempts,
        1,
        "a {status} will never succeed on retry, yet the chunk was sent {attempts} times over {:.0}s",
        started.elapsed().as_secs_f64()
    );
}

#[tokio::test]
async fn a_checksum_rejection_is_not_retried() {
    permanent_failure_is_sent_once(422, "The chunk checksum does not match.").await;
}

#[tokio::test]
async fn a_too_large_rejection_is_not_retried() {
    permanent_failure_is_sent_once(413, "Payload Too Large").await;
}

#[tokio::test]
async fn a_missing_ability_is_not_retried() {
    permanent_failure_is_sent_once(403, "Invalid ability provided.").await;
}

#[tokio::test]
async fn a_revoked_token_stops_the_upload_immediately_without_retrying() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 2_000, 12);
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_000)])
        .inject(|_, _| Some(Reply::json(401, json!({"message": "Unauthenticated."}))));
    let (server, _) = flow.start();
    let started = std::time::Instant::now();
    let result = upload(&api(&server), &pending(dir.path(), primary)).await;
    assert!(matches!(result, Err(AppError::NotPaired)), "{result:?}");
    assert_eq!(chunk_requests(&server, "primary").len(), 1);
    assert!(
        started.elapsed() < Duration::from_secs(3),
        "no back-off before reporting a revoked device"
    );
}

#[tokio::test]
async fn a_rate_limited_chunk_waits_for_the_retry_after_the_server_asked_for() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 500, 13);
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 500)]).inject(|_, attempt| {
        (attempt == 1).then(|| {
            Reply::json(429, json!({"message": "Too Many Attempts."})).header("Retry-After", "5")
        })
    });
    let (server, _) = flow.start();
    upload(&api(&server), &pending(dir.path(), primary))
        .await
        .unwrap();
    let chunks = chunk_requests(&server, "primary");
    assert_eq!(chunks.len(), 2);
    let waited = (chunks[1].received_at - chunks[0].received_at).as_secs_f64();
    assert!(
        waited >= 4.9,
        "retried after {waited:.1}s although the server said Retry-After: 5"
    );
}

// ---- Setup failures --------------------------------------------------------------------------------------------

#[tokio::test]
async fn a_rejected_session_stops_before_any_audio_is_sent() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 2_000, 14);
    let mut flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_000)]);
    flow.session_reply = Some(Reply::json(
        422,
        json!({"message": "The artifacts.0.mime field must be one of the accepted types."}),
    ));
    let (server, _) = flow.start();
    let result = upload(&api(&server), &pending(dir.path(), primary)).await;
    assert!(
        matches!(result, Err(AppError::Server { status: 422, .. })),
        "{result:?}"
    );
    assert!(chunk_requests(&server, "primary").is_empty());
}

#[tokio::test]
async fn an_unauthorised_config_call_stops_everything() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 2_000, 15);
    let mut flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_000)]);
    flow.config_reply = Some(Reply::json(401, json!({"message": "Unauthenticated."})));
    let (server, _) = flow.start();
    assert!(matches!(
        upload(&api(&server), &pending(dir.path(), primary)).await,
        Err(AppError::NotPaired)
    ));
    assert!(server.requests_to("POST", "/api/sessions").is_empty());
}

#[tokio::test]
async fn a_file_that_vanished_from_disk_is_an_io_error_before_any_request_for_it() {
    let dir = tempfile::tempdir().unwrap();
    let (server, _) = Flow::new(1_000, vec![Slot::fresh("primary", 2_000)]).start();
    let result = upload(
        &api(&server),
        &pending(dir.path(), dir.path().join("gone.flac")),
    )
    .await;
    assert!(matches!(result, Err(AppError::Io(_))), "{result:?}");
    assert!(
        server.requests_to("POST", "/api/sessions").is_empty(),
        "the file is hashed before the session is created"
    );
}

// ---- Artifacts -------------------------------------------------------------------------------------------------

#[tokio::test]
async fn per_channel_wavs_are_uploaded_when_the_server_asks_for_them() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 1_500, 16);
    let mic = write_file(dir.path(), "mic.wav", 2_500, 17);
    let system = write_file(dir.path(), "system.wav", 2_500, 18);
    let mut flow = Flow::new(
        1_000,
        vec![
            Slot::fresh("primary", 1_500),
            Slot::fresh("channel_1", 2_500),
            Slot::fresh("channel_2", 2_500),
        ],
    );
    flow.config = fixture("config_channel_artifacts.json");
    let (server, stored) = flow.start();
    let mut item = pending(dir.path(), primary);
    item.mic_wav = Some(mic.clone());
    item.system_wav = Some(system.clone());
    upload(&api(&server), &item).await.unwrap();

    let request = server.requests_to("POST", "/api/sessions")[0].json();
    assert_acceptable_to_the_server(&request, &["audio/flac", "audio/wav"]);
    let artifacts = request["artifacts"].as_array().unwrap();
    assert_eq!(
        artifacts
            .iter()
            .map(|a| a["role"].as_str().unwrap())
            .collect::<Vec<_>>(),
        ["primary", "channel_1", "channel_2"]
    );
    for (a, file) in artifacts[1..].iter().zip([&mic, &system]) {
        assert_eq!(
            (
                a["mime"].as_str(),
                a["codec"].as_str(),
                a["channels"].as_u64()
            ),
            (Some("audio/wav"), Some("pcm_s16le"), Some(1))
        );
        assert_eq!(a["sha256"], file_sha256(file).unwrap().0.as_str());
    }
    let store = stored.lock().unwrap();
    let rebuilt = |role: &str| -> Vec<u8> {
        store
            .iter()
            .filter(|((rec, _), _)| rec == &format!("REC-{role}"))
            .flat_map(|(_, v)| v.clone())
            .collect()
    };
    assert_eq!(rebuilt("channel_1"), std::fs::read(&mic).unwrap());
    assert_eq!(rebuilt("channel_2"), std::fs::read(&system).unwrap());
    assert_eq!(
        rebuilt("primary"),
        std::fs::read(dir.path().join("recording.flac")).unwrap()
    );
    for role in ["primary", "channel_1", "channel_2"] {
        assert_eq!(
            server
                .requests_to("POST", &format!("/api/recordings/REC-{role}/complete"))
                .len(),
            1,
            "{role}"
        );
    }
}

#[tokio::test]
async fn channel_files_are_not_declared_when_only_the_primary_is_required() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 1_500, 19);
    let (server, _) = Flow::new(1_000, vec![Slot::fresh("primary", 1_500)]).start();
    let mut item = pending(dir.path(), primary);
    item.mic_wav = Some(write_file(dir.path(), "mic.wav", 100, 1));
    item.system_wav = Some(write_file(dir.path(), "system.wav", 100, 2));
    upload(&api(&server), &item).await.unwrap();
    assert_eq!(
        server.requests_to("POST", "/api/sessions")[0].json()["artifacts"]
            .as_array()
            .unwrap()
            .len(),
        1
    );
}

#[tokio::test]
async fn voice_notes_use_the_voice_note_artifact_policy() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "note.m4a", 800, 20);
    let mut flow = Flow::new(1_000, vec![Slot::fresh("primary", 800)]);
    flow.config = fixture("config_channel_artifacts.json"); // final_transcript wants channel files, voice_note only the primary
    let (server, _) = flow.start();
    let mut item = pending(dir.path(), primary);
    item.source_app = "voice_note".into();
    item.primary_channels = 1;
    item.mic_wav = Some(write_file(dir.path(), "mic.wav", 100, 1));
    item.system_wav = Some(write_file(dir.path(), "system.wav", 100, 2));
    upload(&api(&server), &item).await.unwrap();
    let request = server.requests_to("POST", "/api/sessions")[0].json();
    let artifacts = request["artifacts"].as_array().unwrap();
    assert_eq!(artifacts.len(), 1);
    assert_eq!(
        (
            artifacts[0]["mime"].as_str(),
            artifacts[0]["channels"].as_u64()
        ),
        (Some("audio/mp4"), Some(1))
    );
    assert_eq!(request["source_app"], "voice_note");
}

#[tokio::test]
async fn container_types_map_to_the_mime_types_the_server_accepts() {
    let cases = [
        ("a.flac", "audio/flac"),
        ("a.FLAC", "audio/flac"),
        ("a.wav", "audio/wav"),
        ("a.ogg", "audio/ogg"),
        ("a.opus", "audio/ogg"),
        ("a.mp3", "audio/mpeg"),
        ("a.m4a", "audio/mp4"),
        ("a.mp4", "audio/mp4"),
        ("a.webm", "audio/webm"),
    ];
    for (name, mime) in cases {
        let dir = tempfile::tempdir().unwrap();
        let primary = write_file(dir.path(), name, 100, 21);
        let (server, _) = Flow::new(1_000, vec![Slot::fresh("primary", 100)]).start();
        upload(&api(&server), &pending(dir.path(), primary))
            .await
            .unwrap();
        let request = server.requests_to("POST", "/api/sessions")[0].json();
        assert_eq!(request["artifacts"][0]["mime"], mime, "{name}");
        assert_acceptable_to_the_server(&request, &ACCEPTED);
    }
}

#[tokio::test]
async fn imported_voice_notes_do_not_claim_a_sample_rate_or_duration_they_were_never_measured_at() {
    // Dropping an m4a/mp3/ogg file into the window queues it with no decoded metadata (duration 0). The server treats a
    // missing sample rate as "unknown"; declaring 16 kHz and 0 ms would store wrong facts about the file.
    for extension in ["mp3", "m4a", "ogg", "webm"] {
        let dir = tempfile::tempdir().unwrap();
        let primary = write_file(dir.path(), &format!("note.{extension}"), 500, 31);
        let (server, _) = Flow::new(1_000, vec![Slot::fresh("primary", 500)]).start();
        let mut item = pending(dir.path(), primary);
        item.source_app = "voice_note".into();
        item.primary_channels = 1;
        item.duration_ms = 0;
        upload(&api(&server), &item).await.unwrap();
        let request = server.requests_to("POST", "/api/sessions")[0].json();
        let artifact = &request["artifacts"][0];
        assert!(
            artifact["sample_rate"].is_null(),
            ".{extension}: declared sample_rate {}",
            artifact["sample_rate"]
        );
        assert!(
            artifact["duration_ms"].is_null(),
            ".{extension}: declared duration_ms {}",
            artifact["duration_ms"]
        );
    }
}

#[tokio::test]
async fn every_audio_extension_the_app_imports_is_declared_with_an_accepted_mime() {
    // Import and a drop on the window (`files::IMPORT_EXTENSIONS`) let these extensions in; the server allow-list
    // must then accept whatever type the uploader declares for them.
    let mut rejected = Vec::new();
    for extension in desktop_lib::files::IMPORT_EXTENSIONS {
        let dir = tempfile::tempdir().unwrap();
        let primary = write_file(dir.path(), &format!("note.{extension}"), 100, 22);
        let (server, _) = Flow::new(1_000, vec![Slot::fresh("primary", 100)]).start();
        upload(&api(&server), &pending(dir.path(), primary))
            .await
            .unwrap();
        let mime = server.requests_to("POST", "/api/sessions")[0].json()["artifacts"][0]["mime"]
            .as_str()
            .unwrap()
            .to_string();
        if !ACCEPTED.contains(&mime.as_str()) {
            rejected.push(format!(".{extension} -> {mime}"));
        }
    }
    assert!(
        rejected.is_empty(),
        "declared types the server would answer with 422: {rejected:?}"
    );
}

// ---- Live transcript -------------------------------------------------------------------------------------------

fn segments() -> Vec<SegmentDto> {
    vec![
        SegmentDto {
            channel: 1,
            speaker: "Me".into(),
            start_ms: 250,
            end_ms: 2_600,
            text: "Hello.".into(),
            words: vec![],
            uncertain: false,
            check: None,
        },
        SegmentDto {
            channel: 2,
            speaker: "Client".into(),
            start_ms: 2_700,
            end_ms: 4_100,
            text: "Hi there.".into(),
            words: vec![],
            uncertain: false,
            check: None,
        },
    ]
}

#[tokio::test]
async fn caption_turns_are_posted_as_the_live_transcript_after_the_audio() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 500, 23);
    let (server, _) = Flow::new(1_000, vec![Slot::fresh("primary", 500)]).start();
    let mut item = pending(dir.path(), primary);
    item.live_segments = segments();
    item.live_provider = Some("elevenlabs".into());
    upload(&api(&server), &item).await.unwrap();

    let posts = server.requests_to("POST", &format!("/api/sessions/{SESSION_ID}/transcripts"));
    assert_eq!(posts.len(), 1);
    let body = posts[0].json();
    assert_eq!(
        (body["kind"].as_str(), body["provider"].as_str()),
        (Some("live"), Some("elevenlabs"))
    );
    assert_eq!(body["segments"].as_array().unwrap().len(), 2);
    assert_eq!(body["segments"][1]["speaker"], "Client");
    let complete =
        server.requests_to("POST", "/api/recordings/REC-primary/complete")[0].received_at;
    assert!(
        posts[0].received_at >= complete,
        "the transcript follows the completion call"
    );
}

#[tokio::test]
async fn a_call_saved_as_audio_only_asks_for_no_transcript_and_posts_no_captions() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 500, 27);
    let (server, _) = Flow::new(1_000, vec![Slot::fresh("primary", 500)]).start();
    let mut item = pending(dir.path(), primary);
    item.live_segments = segments();
    item.transcribe = false;
    upload(&api(&server), &item).await.unwrap();

    let request = server.requests_to("POST", "/api/sessions")[0].json();
    assert_eq!(request["transcribe"], false, "contract 1.8.0-e");
    assert!(server.requests_to("POST", "/api/recordings/REC-primary/complete").len() == 1, "the audio still uploads");
    assert!(
        server.requests_to("POST", &format!("/api/sessions/{SESSION_ID}/transcripts")).is_empty(),
        "\"Not transcribed\" means no transcript of any kind"
    );
}

#[tokio::test]
async fn a_transcribed_call_leaves_the_choice_out_for_older_servers() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 500, 28);
    let (server, _) = Flow::new(1_000, vec![Slot::fresh("primary", 500)]).start();
    upload(&api(&server), &pending(dir.path(), primary)).await.unwrap();
    assert!(server.requests_to("POST", "/api/sessions")[0].json().get("transcribe").is_none(), "absent means transcribe");
}

#[tokio::test]
async fn the_live_provider_defaults_to_assemblyai() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 500, 24);
    let (server, _) = Flow::new(1_000, vec![Slot::fresh("primary", 500)]).start();
    let mut item = pending(dir.path(), primary);
    item.live_segments = segments();
    upload(&api(&server), &item).await.unwrap();
    let body =
        server.requests_to("POST", &format!("/api/sessions/{SESSION_ID}/transcripts"))[0].json();
    assert_eq!(body["provider"], "assemblyai");
}

#[tokio::test]
async fn no_live_transcript_is_posted_when_nothing_was_captioned() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 500, 25);
    let (server, _) = Flow::new(1_000, vec![Slot::fresh("primary", 500)]).start();
    upload(&api(&server), &pending(dir.path(), primary))
        .await
        .unwrap();
    assert!(
        server
            .requests_to("POST", &format!("/api/sessions/{SESSION_ID}/transcripts"))
            .is_empty()
    );
}

#[tokio::test]
async fn a_rejected_live_transcript_does_not_fail_the_upload() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 500, 26);
    let mut flow = Flow::new(1_000, vec![Slot::fresh("primary", 500)]);
    flow.transcript_reply = Reply::json(
        422,
        json!({"message": "Segment timing exceeds the session duration."}),
    );
    let (server, _) = flow.start();
    let mut item = pending(dir.path(), primary);
    item.live_segments = segments();
    assert_eq!(upload(&api(&server), &item).await.unwrap(), SESSION_ID);
}

// ---- Upload queue on disk --------------------------------------------------------------------------------------

#[test]
fn the_queue_survives_a_restart_with_every_field() {
    let dir = tempfile::tempdir().unwrap();
    let path = dir.path().join("uploads.json");
    let mut item = pending(dir.path(), dir.path().join("recording.flac"));
    item.mic_wav = Some(dir.path().join("mic.wav"));
    item.live_segments = segments();
    item.live_provider = Some("assemblyai".into());
    item.attempts = 3;
    item.last_error = Some("Server returned 503: Service Unavailable".into());
    let queue = UploadQueue {
        items: vec![
            item.clone(),
            pending(dir.path(), dir.path().join("two.flac")),
        ],
    };
    queue.save(&path).unwrap();

    let loaded = UploadQueue::load(&path);
    assert_eq!(loaded.items.len(), 2);
    let back = &loaded.items[0];
    assert_eq!(
        (
            back.client_ref.as_str(),
            back.attempts,
            back.primary_channels
        ),
        (item.client_ref.as_str(), 3, 2)
    );
    assert_eq!(back.last_error, item.last_error);
    assert_eq!(back.mic_wav, item.mic_wav);
    assert_eq!(back.live_segments.len(), 2);
    assert_eq!(back.live_segments[1].text, "Hi there.");
    assert!(
        !path.with_extension("json.tmp").exists(),
        "the temporary file is renamed away"
    );
}

#[test]
fn a_missing_empty_or_corrupt_queue_file_loads_as_empty() {
    let dir = tempfile::tempdir().unwrap();
    let path = dir.path().join("uploads.json");
    assert!(UploadQueue::load(&path).items.is_empty());
    for content in ["", "not json", "{", "[]", "{\"items\": 5}"] {
        std::fs::write(&path, content).unwrap();
        assert!(UploadQueue::load(&path).items.is_empty(), "{content:?}");
    }
}

#[test]
fn queue_entries_written_by_an_older_version_still_load() {
    // Older builds had no attempts / last_error / live_* fields.
    let dir = tempfile::tempdir().unwrap();
    let path = dir.path().join("uploads.json");
    let legacy = json!({"items": [{
        "client_ref": "abc", "source_app": "zoom", "client_id": null,
        "started_at": "2026-10-24T09:00:00+00:00", "ended_at": "2026-10-24T09:10:00+00:00", "duration_ms": 600000,
        "dir": "recordings/abc", "primary": "recordings/abc/recording.flac", "primary_channels": 2,
        "mic_wav": null, "system_wav": null
    }]});
    std::fs::write(&path, legacy.to_string()).unwrap();
    let queue = UploadQueue::load(&path);
    assert_eq!(queue.items.len(), 1);
    assert_eq!(
        (
            queue.items[0].attempts,
            queue.items[0].live_segments.len(),
            queue.items[0].last_error.clone()
        ),
        (0, 0, None)
    );
}

#[test]
fn queue_entries_with_fields_from_a_newer_version_still_load() {
    let dir = tempfile::tempdir().unwrap();
    let path = dir.path().join("uploads.json");
    let newer = json!({"items": [{
        "client_ref": "abc", "source_app": "zoom", "client_id": null,
        "started_at": "x", "ended_at": "y", "duration_ms": 1,
        "dir": "d", "primary": "p", "primary_channels": 1, "mic_wav": null, "system_wav": null,
        "priority": "high", "tags": ["a", "b"]
    }], "format": 2});
    std::fs::write(&path, newer.to_string()).unwrap();
    assert_eq!(UploadQueue::load(&path).items.len(), 1);
}

#[test]
fn saving_into_a_missing_directory_is_an_error() {
    let dir = tempfile::tempdir().unwrap();
    assert!(
        UploadQueue::default()
            .save(&dir.path().join("nope").join("uploads.json"))
            .is_err()
    );
}

// ---- v1.1 session lifecycle, verification and queues (A5.1, A6.DR4 DR5 DR7 DR8 DR15) --------------------------

/// Short polling so the verification cases run in well under a second.
const FAST: UploadTiming = UploadTiming {
    poll_every: Duration::from_millis(40),
    poll_for: Duration::from_millis(300),
};

/// For cases that wait for `ready`: polls as often, but the window is long enough for a slow (busy) machine, so only
/// the server's answers decide the number of checks.
const PATIENT: UploadTiming = UploadTiming {
    poll_every: Duration::from_millis(40),
    poll_for: Duration::from_secs(10),
};

fn config_of(flow_config: &Value) -> ServerConfig {
    serde_json::from_value(flow_config.clone()).unwrap()
}

/// Every state the item was persisted in, in order.
type Persisted = Arc<Mutex<Vec<PendingUpload>>>;

async fn attempt_with(server: &MockServer, config: &ServerConfig, item: &mut PendingUpload, timing: UploadTiming) -> Result<UploadOutcome, AppError> {
    upload_with(&api(server), config, item, timing, &|_: &PendingUpload| {}).await
}

async fn attempt(
    server: &MockServer,
    config: &ServerConfig,
    item: &mut PendingUpload,
) -> (Result<UploadOutcome, AppError>, Vec<PendingUpload>) {
    let persisted: Persisted = Arc::new(Mutex::new(Vec::new()));
    let log = persisted.clone();
    let persist = move |p: &PendingUpload| log.lock().unwrap().push(p.clone());
    let result = upload_with(&api(server), config, item, FAST, &persist).await;
    let states = persisted.lock().unwrap().clone();
    (result, states)
}

fn recorded_call(dir: &Path, len: usize) -> PendingUpload {
    let primary = write_file(dir, "recording.flac", len, 41);
    pending(dir, primary)
}

#[tokio::test]
async fn an_open_session_is_finished_instead_of_creating_a_new_one() {
    let dir = tempfile::tempdir().unwrap();
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 1_500)]).v1_1();
    let config = config_of(&flow.config);
    let (server, stored) = flow.start();
    let mut item = recorded_call(dir.path(), 1_500);
    item.server_session_id = Some(OPEN_ID.into());
    item.title = Some("Budget review".into());
    item.client_id = Some("01JB8Q4C1D2E3F4G5H6J7K8M9N".into());

    let (result, _) = attempt(&server, &config, &mut item).await;
    assert_eq!(result.unwrap(), UploadOutcome::Ready { session_id: SESSION_ID.into() });
    assert!(server.requests_to("POST", "/api/sessions").is_empty(), "no second session");
    let finish = server.requests_to("POST", &format!("/api/sessions/{OPEN_ID}/finish"));
    assert_eq!(finish.len(), 1);
    let body = finish[0].json();
    assert_eq!(body["title"], "Budget review");
    assert_eq!(body["client_id"], "01JB8Q4C1D2E3F4G5H6J7K8M9N");
    assert_eq!(body["duration_ms"], 2_530_000);
    assert_eq!(body["ended_at"], "2026-10-24T09:42:10+00:00");
    assert_eq!(body["artifacts"][0]["role"], "primary");
    assert!(body.get("client_ref").is_none() && body.get("started_at").is_none());
    assert!(body.get("transcribe").is_none(), "a transcribed call leaves the choice out");
    assert_eq!(stored.lock().unwrap().len(), 2, "both chunks went to the finished session's slot");
    assert_eq!(item.created_session_id.as_deref(), Some(SESSION_ID));
}

#[tokio::test]
async fn an_open_session_saved_as_audio_only_is_finished_without_a_transcript() {
    let dir = tempfile::tempdir().unwrap();
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 800)]).v1_1();
    let config = config_of(&flow.config);
    let (server, _) = flow.start();
    let mut item = recorded_call(dir.path(), 800);
    item.server_session_id = Some(OPEN_ID.into());
    item.transcribe = false;
    let (result, _) = attempt(&server, &config, &mut item).await;
    result.unwrap();
    assert_eq!(server.requests_to("POST", &format!("/api/sessions/{OPEN_ID}/finish"))[0].json()["transcribe"], false);
}

#[tokio::test]
async fn a_lost_open_session_falls_back_to_a_new_one_shot_session() {
    let dir = tempfile::tempdir().unwrap();
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 800)])
        .v1_1()
        .finish(|_, _| Reply::json(404, fixture("server/sessions_finish_404.json")));
    let config = config_of(&flow.config);
    let (server, _) = flow.start();
    let mut item = recorded_call(dir.path(), 800);
    let original_ref = item.client_ref.clone();
    item.server_session_id = Some(OPEN_ID.into());

    let (result, persisted) = attempt(&server, &config, &mut item).await;
    assert!(result.is_ok(), "{result:?}");
    let created = server.requests_to("POST", "/api/sessions");
    assert_eq!(created.len(), 1);
    let sent_ref = created[0].json()["client_ref"].as_str().unwrap().to_string();
    assert_ne!(sent_ref, original_ref, "a swept session's client_ref must not be reused");
    let parsed = uuid::Uuid::parse_str(&sent_ref).expect("a UUID");
    assert_eq!(parsed.get_version_num(), 4);
    assert_eq!(item.client_ref, sent_ref);
    assert_eq!(item.server_session_id, None);
    assert_eq!(
        persisted.first().map(|p| p.client_ref.clone()),
        Some(sent_ref),
        "the new client_ref is stored before the create, so a retry reuses it"
    );
    assert!(created[0].json()["artifacts"].is_array());
}

#[tokio::test]
async fn a_session_this_item_already_finished_and_that_was_deleted_is_not_recreated() {
    let dir = tempfile::tempdir().unwrap();
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 800)])
        .v1_1()
        .finish(|_, _| Reply::json(404, fixture("server/sessions_finish_404.json")))
        .sessions(|_, _| says(DELETED, json!({"id": OPEN_ID}), &[]));
    let config = config_of(&flow.config);
    let (server, _) = flow.start();
    let mut item = recorded_call(dir.path(), 800);
    item.server_session_id = Some(OPEN_ID.into());
    item.created_session_id = Some(OPEN_ID.into());
    let reference = item.client_ref.clone();
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert_eq!(result.unwrap(), UploadOutcome::Deleted { session_id: OPEN_ID.into() });
    assert_eq!(created_with(&server), [reference], "asked about once, with its own reference: the server answers with the deleted one");
    assert!(chunk_requests(&server, "primary").is_empty());
}

#[tokio::test]
async fn a_v1_server_gets_the_one_shot_create_even_with_an_open_session_id() {
    let dir = tempfile::tempdir().unwrap();
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 800)]);
    let config = config_of(&flow.config);
    assert!(!config.is_v1_1(), "config.json has no api_version");
    let (server, _) = flow.start();
    let mut item = recorded_call(dir.path(), 800);
    item.server_session_id = Some(OPEN_ID.into());
    item.title = Some("Standup".into());
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert!(result.is_ok(), "{result:?}");
    assert!(server.requests_to("POST", &format!("/api/sessions/{OPEN_ID}/finish")).is_empty());
    let created = server.requests_to("POST", "/api/sessions")[0].json();
    assert_eq!(created["client_ref"], "3f2b6c1e-8d4a-4d3e-9a51-2c7f0e9b1a22");
    assert_eq!(created["title"], "Standup");
}

#[tokio::test]
async fn an_assembling_file_is_polled_until_ready_and_only_then_is_the_audio_deleted() {
    let dir = tempfile::tempdir().unwrap();
    let recording = dir.path().join("rec-1");
    std::fs::create_dir_all(&recording).unwrap();
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 1_200)])
        .status(|_, nth| if nth < 2 { "assembling" } else { "ready" });
    let config = config_of(&flow.config);
    let (server, _) = flow.start();
    let mut item = recorded_call(&recording, 1_200);

    let result = attempt_with(&server, &config, &mut item, PATIENT).await;
    assert_eq!(server.requests_to("GET", "/api/recordings/REC-primary").len(), 3);
    assert_eq!(after_attempt(&mut item, false, &result), AfterAttempt::Remove);
    assert!(recording.exists(), "nothing is deleted before the queue applies the outcome");
    delete_local_audio(&item);
    assert!(!recording.exists());
}

#[tokio::test]
async fn files_are_kept_while_the_server_is_still_verifying_and_checked_again_next_cycle() {
    let dir = tempfile::tempdir().unwrap();
    let recording = dir.path().join("rec-2");
    std::fs::create_dir_all(&recording).unwrap();
    let ready = Arc::new(std::sync::atomic::AtomicBool::new(false));
    let switch = ready.clone();
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_500)]).status(move |_, _| {
        if switch.load(std::sync::atomic::Ordering::SeqCst) { "ready" } else { "assembling" }
    });
    let config = config_of(&flow.config);
    let (server, _) = flow.start();
    let mut item = recorded_call(&recording, 2_500);

    let (result, _) = attempt(&server, &config, &mut item).await;
    assert_eq!(result.as_ref().unwrap(), &UploadOutcome::Verifying { session_id: SESSION_ID.into() });
    assert_eq!(after_attempt(&mut item, false, &result), AfterAttempt::Keep);
    assert_eq!(item.state, states::VERIFYING);
    assert!(recording.join("recording.flac").exists(), "the audio stays until the server says ready");
    assert_eq!(item.slots.len(), 1);

    // Next cycle: one status check, no session request and no chunk is sent again.
    let before = server.requests().len();
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert!(matches!(result, Ok(UploadOutcome::Verifying { .. })));
    let since: Vec<String> = server.requests()[before..].iter().map(|r| format!("{} {}", r.method, r.path())).collect();
    assert_eq!(since, ["GET /api/recordings/REC-primary"]);

    ready.store(true, std::sync::atomic::Ordering::SeqCst);
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert_eq!(result.as_ref().unwrap(), &UploadOutcome::Ready { session_id: SESSION_ID.into() });
    assert_eq!(after_attempt(&mut item, true, &result), AfterAttempt::Remove);
    assert_eq!(chunk_requests(&server, "primary").len(), 3, "each chunk was sent once");
    assert_eq!(server.requests_to("POST", "/api/sessions").len(), 1);
}

#[tokio::test]
async fn a_failed_verification_is_uploaded_again_once_and_then_reported() {
    let dir = tempfile::tempdir().unwrap();
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 1_500)]).status(|_, _| "failed");
    let config = config_of(&flow.config);
    let (server, _) = flow.start();
    let mut item = recorded_call(dir.path(), 1_500);

    let (result, _) = attempt(&server, &config, &mut item).await;
    let error = result.as_ref().unwrap_err();
    assert_eq!(error.to_string(), UNVERIFIABLE);
    assert!(is_final_failure(error));
    assert_eq!(item.full_restarts, 1);
    let indexes: Vec<u64> = chunk_requests(&server, "primary").iter().map(index_of).collect();
    assert_eq!(indexes, [0, 1, 0, 1], "the whole file went twice, from chunk 0");
    assert_eq!(server.requests_to("POST", "/api/recordings/REC-primary/complete").len(), 2);
    assert_eq!(after_attempt(&mut item, false, &result), AfterAttempt::Keep);
    assert_eq!(item.state, states::FAILED);
    assert_eq!(item.last_error.as_deref(), Some(UNVERIFIABLE));
}

#[tokio::test]
async fn a_verification_failure_at_completion_restarts_from_chunk_zero() {
    let dir = tempfile::tempdir().unwrap();
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_100)]).complete(|_, nth| {
        if nth == 0 {
            Reply::json(422, fixture("server/recordings_complete_422_verification_failed.json"))
        } else {
            Reply::json(202, json!({"status": "ready"}))
        }
    });
    let config = config_of(&flow.config);
    let (server, _) = flow.start();
    let mut item = recorded_call(dir.path(), 2_100);
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert!(matches!(result, Ok(UploadOutcome::Ready { .. })), "{result:?}");
    let indexes: Vec<u64> = chunk_requests(&server, "primary").iter().map(index_of).collect();
    assert_eq!(indexes, [0, 1, 2, 0, 1, 2]);
    assert_eq!(item.full_restarts, 1);
    assert!(
        server.requests_to("GET", "/api/recordings/REC-primary").is_empty(),
        "complete said ready: nothing to poll"
    );
}

#[tokio::test]
async fn missing_chunks_reported_at_completion_are_sent_and_completion_repeated() {
    let dir = tempfile::tempdir().unwrap();
    // The first upload of chunk 1 is acknowledged but lost on the server.
    let lose = Arc::new(std::sync::atomic::AtomicBool::new(true));
    let flag = lose.clone();
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_500)])
        .inject(move |index, attempt| {
            (index == 1 && attempt == 1 && flag.load(std::sync::atomic::Ordering::SeqCst))
                .then(|| Reply::json(200, json!({"received_chunks": [0, 1], "total_chunks": 3, "status": "uploading"})))
        })
        .status(|_, _| "uploading")
        .complete(|_, nth| {
            if nth == 0 {
                Reply::json(422, json!({"message": "Upload is incomplete.", "code": "upload_incomplete", "missing_chunks": [1]}))
            } else {
                Reply::json(202, json!({"status": "ready"}))
            }
        });
    let config = config_of(&flow.config);
    let (server, stored) = flow.start();
    let mut item = recorded_call(dir.path(), 2_500);
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert!(matches!(result, Ok(UploadOutcome::Ready { .. })), "{result:?}");
    assert_eq!(server.requests_to("POST", "/api/recordings/REC-primary/complete").len(), 2);
    assert!(stored.lock().unwrap().contains_key(&("REC-primary".to_string(), 1)));
    let _ = lose;
}

#[tokio::test]
async fn a_chunk_refused_because_the_upload_is_already_complete_stops_the_sending() {
    let dir = tempfile::tempdir().unwrap();
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 3_000)]).inject(|index, _| {
        (index == 1).then(|| Reply::json(409, json!({"message": "Recording upload is already complete.", "code": "upload_complete"})))
    });
    let config = config_of(&flow.config);
    let (server, _) = flow.start();
    let mut item = recorded_call(dir.path(), 3_000);
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert!(matches!(result, Ok(UploadOutcome::Ready { .. })), "{result:?}");
    let indexes: Vec<u64> = chunk_requests(&server, "primary").iter().map(index_of).collect();
    assert_eq!(indexes, [0, 1], "no chunk after the 409, and no retry of it");
    assert!(server.requests_to("POST", "/api/recordings/REC-primary/complete").is_empty());
    assert_eq!(server.requests_to("GET", "/api/recordings/REC-primary").len(), 1);
}

#[tokio::test]
async fn a_tombstone_answer_means_the_session_was_deleted_and_nothing_is_sent() {
    let dir = tempfile::tempdir().unwrap();
    let mut flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_000)]);
    flow.session_reply = Some(Reply::json(200, fixture("server/sessions_store_200_after_delete.json")));
    let config = config_of(&flow.config);
    let (server, _) = flow.start();
    let mut item = recorded_call(dir.path(), 2_000);
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert!(matches!(result, Ok(UploadOutcome::Deleted { .. })), "{result:?}");
    assert!(chunk_requests(&server, "primary").is_empty());
    // The server never had all of its sound: it stays here, and its row says what to do.
    assert_eq!(after_attempt(&mut item, false, &result), AfterAttempt::Keep);
    assert_eq!((item.state.as_str(), item.last_error.as_deref(), item.attempts), (states::FAILED, Some(DELETED_THERE), 0));
}

/// A file as the server last told of it.
fn told(status: &str) -> UploadSlot {
    UploadSlot { id: "REC-primary".into(), role: "primary".into(), status: status.into(), chunk_size_bytes: 1_000 }
}

/// The answers to a create: the recording is there, or it was deleted. A deleted one lists its files while it can be
/// restored; an upload that wasn't finished is erased at once, as anything whose time in the Trash is over: no files.
const THERE: &str = "session_created.json";
const DELETED: &str = "server/sessions_store_200_after_delete.json";

/// One of these answers, with a file of two chunks: its status and the chunks the server has.
fn answer(name: &str, file: Option<(&str, &[u64])>) -> Reply {
    let mut answer = fixture(name);
    answer["recordings"] = file
        .map(|(status, received)| json!({"id": "REC-primary", "role": "primary", "upload": {"chunk_size_bytes": 1_000, "total_chunks": 2, "received_chunks": received, "status": status}}))
        .into_iter()
        .collect();
    Reply::json(200, answer)
}

/// "Try again" on its row (as `actions::retry_upload`), after the queue was stored and read again. Until then it waits.
fn try_again(dir: &Path, item: &PendingUpload) -> PendingUpload {
    let path = dir.join("uploads.json");
    UploadQueue { items: vec![item.clone()] }.save(&path).unwrap();
    let mut queue = UploadQueue::load(&path);
    assert!(queue.sendable(None).is_empty(), "nothing goes by itself");
    assert_eq!(queue.retry_failed(None), 1);
    queue.items.remove(0)
}

#[test]
fn a_recording_deleted_before_all_of_its_sound_was_there_keeps_it_here() {
    let deleted: Result<UploadOutcome, AppError> = Ok(UploadOutcome::Deleted { session_id: SESSION_ID.into() });
    let item = |files: &[&str]| PendingUpload { slots: files.iter().map(|s| told(s)).collect(), created_session_id: Some(SESSION_ID.into()), state: states::UPLOADING.into(), ..PendingUpload::default() };
    for (files, verifying) in [(&[][..], false), (&["pending"], false), (&["uploading"], false), (&["assembling"], true), (&["failed"], true), (&["ready", "uploading"], false)] {
        let mut item = item(files);
        let reference = item.client_ref.clone();
        assert_eq!(after_attempt(&mut item, verifying, &deleted), AfterAttempt::Keep, "{files:?}");
        assert_eq!((item.state.as_str(), item.last_error.as_deref(), item.attempts), (states::FAILED, Some(DELETED_THERE), 0), "{files:?}");

        // Tried again and deleted there still: once more by itself, as a recording the server has not seen.
        item.state = states::QUEUED.into();
        assert_eq!(after_attempt(&mut item, false, &deleted), AfterAttempt::Keep, "{files:?}");
        assert_eq!((item.state.as_str(), item.last_error.as_deref(), item.server_session(), item.slots.len()), (states::QUEUED, None, None, 0), "{files:?}");
        assert_ne!(item.client_ref, reference, "{files:?}");

        // Deleted again on its way: its row says so, it never goes round and round.
        assert_eq!(after_attempt(&mut item, false, &deleted), AfterAttempt::Keep, "{files:?}");
        assert_eq!((item.state.as_str(), item.last_error.as_deref()), (states::FAILED, Some(DELETED_THERE)), "{files:?}");
    }
    // The server had all of it: it goes here too, as before.
    for files in [&["ready"][..], &["ready", "ready", "ready"]] {
        assert_eq!(after_attempt(&mut item(files), false, &deleted), AfterAttempt::Remove, "{files:?}");
    }
}

#[tokio::test]
async fn try_again_uploads_a_recording_deleted_there_as_a_new_one() {
    // However the upload heard of it: from its create, from the finish of the call's open session, or from a look at a
    // file the server checks.
    for heard in ["create", "finish", "check"] {
        let dir = tempfile::tempdir().unwrap();
        let first = recorded_call(dir.path(), 2_000);
        let reference = first.client_ref.clone();
        let deleted = reference.clone();
        let flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_000)])
            .v1_1()
            .finish(|_, _| Reply::json(404, fixture("server/sessions_finish_404.json")))
            .sessions(move |request, _| if request.json()["client_ref"] == deleted.as_str() { answer(DELETED, None) } else { answer(THERE, Some(("pending", &[]))) });
        let config = config_of(&flow.config);
        let (server, stored) = flow.start();
        let mut item = match heard {
            "create" => first,
            "finish" => PendingUpload { server_session_id: Some(OPEN_ID.into()), created_session_id: Some(OPEN_ID.into()), ..first },
            _ => PendingUpload { state: states::VERIFYING.into(), created_session_id: Some(SESSION_ID.into()), slots: vec![UploadSlot { id: "GONE".into(), ..told("assembling") }], ..first },
        };

        let (result, _) = attempt(&server, &config, &mut item).await;
        assert!(matches!(result, Ok(UploadOutcome::Deleted { .. })), "{heard}: {result:?}");
        assert_eq!(after_attempt(&mut item, heard == "check", &result), AfterAttempt::Keep, "{heard}: its sound stays here");
        assert_eq!((item.state.as_str(), item.last_error.as_deref()), (states::FAILED, Some(DELETED_THERE)), "{heard}");

        let mut item = try_again(dir.path(), &item);
        let row = item.id();
        let (result, _) = attempt(&server, &config, &mut item).await;
        assert!(matches!(result, Ok(UploadOutcome::Deleted { .. })), "{heard}: {result:?}");
        assert_eq!(after_attempt(&mut item, false, &result), AfterAttempt::Keep, "{heard}: still here");
        assert_eq!((item.id(), item.state.as_str(), item.last_error.as_deref()), (row, states::QUEUED, None), "{heard}: the same row, and the next round sends it");
        assert!(chunk_requests(&server, "primary").is_empty(), "{heard}: nothing went to the deleted one");

        let (result, _) = attempt(&server, &config, &mut item).await;
        assert!(matches!(result, Ok(UploadOutcome::Ready { .. })), "{heard}: {result:?}");
        assert_eq!(after_attempt(&mut item, false, &result), AfterAttempt::Remove, "{heard}: all of it is there now");
        assert_eq!(stored.lock().unwrap().values().flatten().count(), 2_000, "{heard}: the whole file");
        let asked: Vec<String> = server.requests_to("POST", "/api/sessions").iter().map(|r| r.json()["client_ref"].as_str().unwrap().to_string()).collect();
        let (new, before) = asked.split_last().unwrap();
        assert!(before.iter().all(|r| *r == reference), "{heard}: {asked:?}");
        assert_eq!(uuid::Uuid::parse_str(new).expect("a UUID").get_version_num(), 4, "{heard}");
        assert_ne!(*new, reference, "{heard}: a new recording");
    }
}

#[tokio::test]
async fn a_recording_restored_before_try_again_goes_on_where_it_was() {
    let dir = tempfile::tempdir().unwrap();
    let flow = Flow::new(1_000, vec![Slot { role: "primary", size: 2_000, already_received: vec![0], status: "uploading" }])
        .sessions(|_, nth| answer(if nth == 0 { DELETED } else { THERE }, Some(("uploading", &[0]))));
    let config = config_of(&flow.config);
    let (server, _) = flow.start();
    let mut item = recorded_call(dir.path(), 2_000);
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert_eq!(after_attempt(&mut item, false, &result), AfterAttempt::Keep, "{result:?}");
    assert_eq!(item.last_error.as_deref(), Some(DELETED_THERE));

    let mut item = try_again(dir.path(), &item);
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert!(matches!(result, Ok(UploadOutcome::Ready { .. })), "{result:?}");
    assert_eq!(chunk_requests(&server, "primary").iter().map(index_of).collect::<Vec<_>>(), [1], "only what was missing");
    assert!(server.requests_to("POST", "/api/sessions").iter().all(|r| r.json()["client_ref"] == item.client_ref.as_str()), "the same recording, no second one");
    assert!(!item.deleted_there, "deleted once more, its row says so once more");
}

#[tokio::test]
async fn a_recording_that_lies_in_the_trash_with_all_of_its_sound_goes_here_as_before() {
    let dir = tempfile::tempdir().unwrap();
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_000)]).sessions(|_, _| answer(DELETED, Some(("ready", &[0, 1]))));
    let config = config_of(&flow.config);
    let (server, _) = flow.start();
    // When this computer last heard of it, the server was still putting it together.
    let mut item = PendingUpload { slots: vec![told("assembling")], ..recorded_call(dir.path(), 2_000) };
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert!(matches!(result, Ok(UploadOutcome::Deleted { .. })), "{result:?}");
    assert_eq!(after_attempt(&mut item, false, &result), AfterAttempt::Remove);
}

// ---- What a 404 and a missing file mean ------------------------------------------------------------------------------

/// The answer to a create or a finish: what it says of the session, and the files it names with their status.
fn says(name: &str, session: Value, files: &[(&str, &str)]) -> Reply {
    let mut answer = fixture(name);
    answer["session"]["id"] = json!(SESSION_ID);
    for (key, value) in session.as_object().unwrap() {
        answer["session"][key] = value.clone();
    }
    answer["recordings"] = files
        .iter()
        .map(|(role, status)| json!({"id": format!("REC-{role}"), "role": role, "upload": {"chunk_size_bytes": 1_000, "total_chunks": 2, "received_chunks": [], "status": status}}))
        .collect();
    Reply::json(200, answer)
}

/// The reference of every create so far.
fn created_with(server: &MockServer) -> Vec<String> {
    server.requests_to("POST", "/api/sessions").iter().map(|r| r.json()["client_ref"].as_str().unwrap().to_string()).collect()
}

/// An upload that hears a 404 next: the app starts while the server still checks its file ("check"), it finishes the
/// call's open session once more ("finish"), or it looks at the file right after its create ("look"). `asked` answers
/// every create from then on.
fn hears_404(way: &str, dir: &Path, asked: impl Fn(usize) -> Reply + Send + Sync + 'static) -> (MockServer, ServerConfig, PendingUpload) {
    let first = usize::from(way == "look");
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_000)])
        .v1_1()
        .finish(|_, _| Reply::json(404, fixture("server/sessions_finish_404.json")))
        .sessions(move |_, nth| {
            if nth >= first {
                return asked(nth - first);
            }
            let mut there = fixture(THERE);
            there["recordings"] = json!([{"id": "GONE", "role": "primary", "upload": {"chunk_size_bytes": 1_000, "total_chunks": 2, "received_chunks": [0, 1], "status": "assembling"}}]);
            Reply::json(200, there)
        });
    let config = config_of(&flow.config);
    let (server, _) = flow.start();
    let call = recorded_call(dir, 2_000);
    let item = match way {
        "check" => PendingUpload { state: states::VERIFYING.into(), created_session_id: Some(SESSION_ID.into()), slots: vec![UploadSlot { id: "GONE".into(), ..told("assembling") }], ..call },
        "finish" => PendingUpload { server_session_id: Some(OPEN_ID.into()), created_session_id: Some(OPEN_ID.into()), slots: vec![told("assembling")], ..call },
        _ => call,
    };
    (server, config, item)
}

#[tokio::test]
async fn a_whole_recording_deleted_on_purpose_goes_here_too_however_the_upload_hears_of_it() {
    for way in ["check", "finish", "look"] {
        let dir = tempfile::tempdir().unwrap();
        // The server finished it after this computer last looked; then it was deleted, on the phone for example.
        let (server, config, mut item) = hears_404(way, dir.path(), |_| says(DELETED, json!({}), &[("primary", "ready")]));
        let reference = item.client_ref.clone();
        let (result, _) = attempt(&server, &config, &mut item).await;
        assert_eq!(result.as_ref().unwrap(), &UploadOutcome::Deleted { session_id: SESSION_ID.into() }, "{way}");
        assert_eq!(after_attempt(&mut item, way == "check", &result), AfterAttempt::Remove, "{way}: it lies in the Trash there with all of its sound");
        assert_eq!(created_with(&server), vec![reference; if way == "look" { 2 } else { 1 }], "{way}: asked about once, and it is no new recording");
        assert!(chunk_requests(&server, "primary").is_empty(), "{way}: nothing is sent");
    }
}

#[tokio::test]
async fn a_recording_erased_for_good_after_it_was_whole_goes_here_too() {
    // The server took all of it, and the app was closed before the copy here went. A recording that was erased since lists
    // no files, so what this computer heard before still counts.
    for way in ["create", "finish"] {
        let dir = tempfile::tempdir().unwrap();
        let (server, config, mut item) = hears_404("finish", dir.path(), |_| says(DELETED, json!({}), &[]));
        item.slots = vec![told("ready")];
        if way == "create" {
            (item.server_session_id, item.created_session_id) = (None, Some(SESSION_ID.into()));
        }
        let (result, _) = attempt(&server, &config, &mut item).await;
        assert_eq!(result.as_ref().unwrap(), &UploadOutcome::Deleted { session_id: SESSION_ID.into() }, "{way}");
        assert_eq!(after_attempt(&mut item, false, &result), AfterAttempt::Remove, "{way}: erased on purpose, so its sound goes here too");
        assert_eq!(created_with(&server).len(), 1, "{way}: no new recording");
    }
}

#[tokio::test]
async fn a_recording_deleted_before_it_was_whole_stays_here_however_the_upload_hears_of_it() {
    for way in ["check", "finish", "look"] {
        // Erased at once, as every upload that isn't finished, or one whose file the server never could use.
        for files in [&[][..], &[("primary", "assembling")], &[("primary", "failed")]] {
            let dir = tempfile::tempdir().unwrap();
            let (server, config, mut item) = hears_404(way, dir.path(), move |_| says(DELETED, json!({}), files));
            let (result, _) = attempt(&server, &config, &mut item).await;
            assert_eq!(result.as_ref().unwrap(), &UploadOutcome::Deleted { session_id: SESSION_ID.into() }, "{way} {files:?}");
            assert_eq!(after_attempt(&mut item, way == "check", &result), AfterAttempt::Keep, "{way} {files:?}: its sound is nowhere else");
            assert_eq!((item.state.as_str(), item.last_error.as_deref()), (states::FAILED, Some(DELETED_THERE)), "{way} {files:?}");
            assert_eq!(created_with(&server).len(), if way == "look" { 2 } else { 1 }, "{way} {files:?}: asked about once");
        }
    }
}

#[tokio::test]
async fn without_an_answer_about_a_404_nothing_is_decided_and_the_upload_waits() {
    let whole = || says(DELETED, json!({}), &[("primary", "ready")]);
    for way in ["check", "finish", "look"] {
        let dir = tempfile::tempdir().unwrap();
        let (server, config, mut item) = hears_404(way, dir.path(), move |nth| if nth == 0 { Reply::json(503, json!({"message": "Service Unavailable"})) } else { whole() });
        let (before, verifying) = (item.clone(), way == "check");
        let (result, _) = attempt(&server, &config, &mut item).await;
        assert_eq!(result.as_ref().err().and_then(AppError::status), Some(503), "{way}: {result:?}");
        assert_eq!(after_attempt(&mut item, verifying, &result), AfterAttempt::Keep, "{way}");
        assert_eq!(item.state, if verifying { states::VERIFYING } else { states::QUEUED }, "{way}: it waits as before");
        assert_eq!((&item.client_ref, &item.server_session_id, item.deleted_there), (&before.client_ref, &before.server_session_id, false), "{way}");
        assert_eq!((item.server_session().as_deref(), item.slots.len()), (Some(SESSION_ID), 1), "{way}: it knows its recording still");

        // The next round asks once more, and hears that all of it lies in the Trash.
        let (result, _) = attempt(&server, &config, &mut item).await;
        assert_eq!(after_attempt(&mut item, verifying, &result), AfterAttempt::Remove, "{way}: {result:?}");
    }

    // No connection at all: the same.
    let dir = tempfile::tempdir().unwrap();
    let server = MockServer::start(Router::new().route("POST", "/api/sessions", |_, _| Action::Drop));
    let (_, config, mut item) = hears_404("check", dir.path(), move |_| whole());
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert!(result.is_err(), "{result:?}");
    assert_eq!((after_attempt(&mut item, true, &result), item.state.as_str()), (AfterAttempt::Keep, states::VERIFYING));
}

#[tokio::test]
async fn an_upload_whose_files_the_server_dropped_goes_up_once_more_as_a_new_recording() {
    // It stood still for the days the server keeps an unfinished upload. This computer comes back to it at the next start,
    // with the finish of the call's open session, for an imported file, or with an entry an older version wrote.
    for way in ["start", "finish", "import", "older"] {
        let dir = tempfile::tempdir().unwrap();
        let mut item = if way == "import" { imported_note(dir.path(), 2_000) } else { recorded_call(dir.path(), 2_000) };
        let reference = item.client_ref.clone();
        let old = reference.clone();
        let dropped = || says(THERE, json!({"status": "failed"}), &[]);
        let flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_000)])
            .v1_1()
            .finish(move |_, _| dropped())
            .sessions(move |request, _| if request.json()["client_ref"] == old.as_str() { dropped() } else { says(THERE, json!({"id": "NEW"}), &[("primary", "pending")]) });
        let config = config_of(&flow.config);
        let (server, stored) = flow.start();
        if way == "older" {
            let mut entry = serde_json::to_value(&item).unwrap();
            for later in ["state", "slots", "created_session_id", "server_session_id", "deleted_there", "full_restarts", "progress"] {
                entry.as_object_mut().unwrap().remove(later).expect(later);
            }
            item = serde_json::from_value(entry).unwrap();
        } else {
            item.created_session_id = Some(SESSION_ID.into());
            item.slots = vec![told("uploading")];
        }
        item.server_session_id = (way == "finish").then(|| OPEN_ID.to_string());
        item.state = states::UPLOADING.into(); // as the round does before each attempt

        let (result, persisted) = attempt(&server, &config, &mut item).await;
        assert_eq!(result.as_ref().unwrap(), &UploadOutcome::Ready { session_id: "NEW".into() }, "{way}");
        assert_eq!(stored.lock().unwrap().values().flatten().count(), 2_000, "{way}: the whole file went");
        let refs = created_with(&server);
        let new = refs.last().unwrap();
        assert_eq!(refs, if way == "finish" { vec![new.clone()] } else { vec![reference.clone(), new.clone()] }, "{way}: once more, and only once");
        assert_ne!(*new, reference, "{way}: as a new recording");
        assert_eq!(uuid::Uuid::parse_str(new).expect("a UUID").get_version_num(), 4, "{way}");
        assert_eq!((&persisted[0].client_ref, persisted[0].server_session()), (new, None), "{way}: stored before it is sent, so a crash makes no third one");
        assert!(persisted.iter().all(|p| p.state == states::UPLOADING), "{way}: its row goes on as an upload");
        assert_eq!(after_attempt(&mut item, false, &result), AfterAttempt::Remove, "{way}: the server has all of it now");
    }
}

#[tokio::test]
async fn an_answer_without_files_for_the_new_recording_too_stops_the_upload_and_keeps_its_sound() {
    let dir = tempfile::tempdir().unwrap();
    // The first three creates are answered without a file.
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_000)])
        .sessions(|_, nth| says(THERE, json!({"status": "uploading"}), if nth < 3 { &[] } else { &[("primary", "pending")] }));
    let config = config_of(&flow.config);
    let (server, stored) = flow.start();
    let mut item = recorded_call(dir.path(), 2_000);
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert_eq!(result.as_ref().map_err(ToString::to_string).unwrap_err(), NOT_THERE, "never uploaded without a file there");
    assert_eq!(created_with(&server).len(), 2, "once more as a new recording, and no more");
    assert_eq!(after_attempt(&mut item, false, &result), AfterAttempt::Keep);
    assert_eq!((item.state.as_str(), item.last_error.as_deref()), (states::FAILED, Some(NOT_THERE)));

    // Nothing by itself from here on (`try_again` looks). A press is one go more, and that one is a new recording again.
    let mut item = try_again(dir.path(), &item);
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert!(matches!(result, Ok(UploadOutcome::Ready { .. })), "{result:?}");
    assert_eq!(stored.lock().unwrap().values().flatten().count(), 2_000);
    let refs = created_with(&server);
    assert_eq!((refs.len(), &refs[1]), (4, &refs[2]));
    assert!(refs[0] != refs[1] && refs[2] != refs[3], "{refs:?}");
}

/// A call with a file of each side beside the mixed one, and a server that asks for all three.
fn call_with_sides(dir: &Path) -> (Flow, PendingUpload) {
    let mut flow = Flow::new(1_000, vec![Slot::fresh("primary", 1_500), Slot::fresh("channel_1", 2_500), Slot::fresh("channel_2", 2_500)]);
    flow.config = fixture("config_channel_artifacts.json");
    let sides = (write_file(dir, "mic.wav", 2_500, 17), write_file(dir, "system.wav", 2_500, 18));
    let item = PendingUpload { mic_wav: Some(sides.0), system_wav: Some(sides.1), created_session_id: Some(SESSION_ID.into()), ..recorded_call(dir, 1_500) };
    (flow, item)
}

#[tokio::test]
async fn a_file_the_answer_does_not_name_is_missed() {
    let two = [("primary", "ready"), ("channel_1", "ready")];
    let three = [("primary", "pending"), ("channel_1", "pending"), ("channel_2", "pending")];

    // The last file was dropped when the upload stood still: all of them go once more, as a new recording.
    let dir = tempfile::tempdir().unwrap();
    let (flow, mut item) = call_with_sides(dir.path());
    let flow = flow.sessions(move |_, nth| if nth == 0 { says(THERE, json!({"status": "failed"}), &two) } else { says(THERE, json!({"id": "NEW"}), &three) });
    let config = config_of(&flow.config);
    let (server, stored) = flow.start();
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert_eq!(result.as_ref().unwrap(), &UploadOutcome::Ready { session_id: "NEW".into() });
    assert_eq!(stored.lock().unwrap().values().flatten().count(), 1_500 + 2_500 + 2_500, "every file");

    // The server had been done with it: it doesn't go by itself, and it doesn't count as uploaded.
    let dir = tempfile::tempdir().unwrap();
    let (flow, mut item) = call_with_sides(dir.path());
    let flow = flow.sessions(move |_, _| says(THERE, json!({"status": "completed"}), &two));
    let config = config_of(&flow.config);
    let (server, stored) = flow.start();
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert_eq!(result.as_ref().map_err(ToString::to_string).unwrap_err(), NOT_THERE);
    assert_eq!(after_attempt(&mut item, false, &result), AfterAttempt::Keep);
    assert!(stored.lock().unwrap().is_empty());

    // Deleted there with two of the three files: its sound stays here.
    let dir = tempfile::tempdir().unwrap();
    let (flow, mut item) = call_with_sides(dir.path());
    let flow = flow.sessions(move |_, _| says(DELETED, json!({}), &two));
    let config = config_of(&flow.config);
    let (server, _) = flow.start();
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert_eq!(result.as_ref().unwrap(), &UploadOutcome::Deleted { session_id: SESSION_ID.into() });
    assert_eq!(after_attempt(&mut item, false, &result), AfterAttempt::Keep);
    assert_eq!(item.last_error.as_deref(), Some(DELETED_THERE));
}

#[tokio::test]
async fn an_upload_waits_for_the_files_it_was_made_with_whatever_the_server_asks_for_since() {
    // Made with one file, and the server asks for three since: the one is all there is.
    let dir = tempfile::tempdir().unwrap();
    let (flow, item) = call_with_sides(dir.path());
    let flow = flow.sessions(|_, _| says(THERE, json!({"status": "completed"}), &[("primary", "ready")]));
    let config = config_of(&flow.config);
    let (server, _) = flow.start();
    let mut item = PendingUpload { slots: vec![told("assembling")], ..item };
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert!(matches!(result, Ok(UploadOutcome::Ready { .. })), "{result:?}");
    assert_eq!(created_with(&server).len(), 1);

    // Made with three, and it asks for one since: the other two go there still, and count. An entry of an older version, or
    // one whose answer got lost, has no record of them: the server's list tells it.
    for recorded in [true, false] {
        let dir = tempfile::tempdir().unwrap();
        let (mut flow, item) = call_with_sides(dir.path());
        flow.config = fixture("config.json");
        let flow = flow
            .sessions(|_, _| says(THERE, json!({}), &[("primary", "ready"), ("channel_1", "pending"), ("channel_2", "pending")]))
            .status(|role, _| if role == "channel_2" { "assembling" } else { "ready" });
        let config = config_of(&flow.config);
        let (server, stored) = flow.start();
        let slots = ["primary", "channel_1", "channel_2"].map(|role| UploadSlot { id: format!("REC-{role}"), role: role.into(), ..told("pending") });
        let mut item = if recorded { PendingUpload { slots: slots.into(), ..item } } else { PendingUpload { created_session_id: None, ..item } };
        let (result, _) = attempt(&server, &config, &mut item).await;
        assert_eq!(stored.lock().unwrap().values().flatten().count(), 2_500 + 2_500, "recorded {recorded}: both sides");
        assert!(matches!(result, Ok(UploadOutcome::Verifying { .. })), "recorded {recorded}: the server isn't done with the last one: {result:?}");
        assert_eq!(after_attempt(&mut item, false, &result), AfterAttempt::Keep, "recorded {recorded}: so its sound stays here");
    }

    // A kind of file that isn't here holds nothing up, as before.
    let dir = tempfile::tempdir().unwrap();
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_000)]).sessions(|_, _| says(THERE, json!({}), &[("primary", "pending"), ("made_there", "pending")]));
    let config = config_of(&flow.config);
    let (server, stored) = flow.start();
    let mut item = recorded_call(dir.path(), 2_000);
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert!(matches!(result, Ok(UploadOutcome::Ready { .. })), "{result:?}");
    assert_eq!(stored.lock().unwrap().values().flatten().count(), 2_000);
}

#[tokio::test]
async fn a_recording_the_server_once_had_whole_never_goes_up_a_second_time_by_itself() {
    // What the server says of one whose sound its own rules cleaned up. The last one it says nothing of: this computer
    // sent all of its files, and the server took them.
    let cleaned = [
        json!({"status": "completed"}),
        json!({"status": "processing"}),
        json!({"status": "audio_only"}),
        json!({"status": "failed", "transcript": {"final_status": "failed"}}),
        json!({"status": "failed", "audio_deleted_at": "2026-11-24T09:00:00+00:00"}),
        json!({"status": "a state of a later server"}),
        json!({"status": "failed"}),
    ];
    let last = cleaned.len() - 1;
    for (n, session) in cleaned.into_iter().enumerate() {
        // Heard from the create, and once more from a look at the file when the app starts.
        for way in ["start", "check"] {
            let case = format!("{way} {session}");
            let dir = tempfile::tempdir().unwrap();
            let call = recorded_call(dir.path(), 2_000);
            let (reference, session) = (call.client_ref.clone(), session.clone());
            let first = reference.clone();
            let flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_000)])
                .sessions(move |request, _| if request.json()["client_ref"] == first.as_str() { says(THERE, session.clone(), &[]) } else { says(THERE, json!({"id": "NEW"}), &[("primary", "pending")]) });
            let config = config_of(&flow.config);
            let (server, stored) = flow.start();
            let sent = if way == "check" || n == last { "assembling" } else { "uploading" };
            let state = if way == "check" { states::VERIFYING } else { states::QUEUED };
            let mut item = PendingUpload { state: state.into(), created_session_id: Some(SESSION_ID.into()), slots: vec![UploadSlot { id: "GONE".into(), ..told(sent) }], ..call };

            let (result, _) = attempt(&server, &config, &mut item).await;
            assert_eq!(result.as_ref().map_err(ToString::to_string).unwrap_err(), NOT_THERE, "{case}: a list without files is never all of it");
            assert_eq!(after_attempt(&mut item, way == "check", &result), AfterAttempt::Keep, "{case}: its sound stays here");
            assert_eq!((item.state.as_str(), item.last_error.as_deref()), (states::FAILED, Some(NOT_THERE)), "{case}");
            assert_eq!((created_with(&server), stored.lock().unwrap().len()), (vec![reference.clone()], 0), "{case}: no second recording by itself");
            assert_eq!(item.server_session().as_deref(), Some(SESSION_ID), "{case}: its row still names its recording");

            // The person wants it there: Try again sends it as a new one.
            let mut item = try_again(dir.path(), &item);
            let (result, _) = attempt(&server, &config, &mut item).await;
            assert_eq!(result.as_ref().unwrap(), &UploadOutcome::Ready { session_id: "NEW".into() }, "{case}");
            assert_eq!(stored.lock().unwrap().values().flatten().count(), 2_000, "{case}");
        }
    }
}

#[tokio::test]
async fn a_recording_nobody_can_tell_about_any_more_waits_for_try_again() {
    // Its time in the Trash is over, or it was made under another sign-in: the server doesn't know it, and the question
    // about it made a new one. That it was deleted is not known, so its row doesn't say so.
    for way in ["check", "finish"] {
        let dir = tempfile::tempdir().unwrap();
        let (server, config, mut item) = hears_404(way, dir.path(), |_| says(THERE, json!({"id": "NEW"}), &[("primary", "pending")]));
        let reference = item.client_ref.clone();
        let (result, _) = attempt(&server, &config, &mut item).await;
        assert_eq!(result.as_ref().map_err(ToString::to_string).unwrap_err(), NOT_THERE, "{way}");
        assert_eq!(after_attempt(&mut item, way == "check", &result), AfterAttempt::Keep, "{way}");
        assert_eq!((item.state.as_str(), item.last_error.as_deref()), (states::FAILED, Some(NOT_THERE)), "{way}");
        assert!(chunk_requests(&server, "primary").is_empty(), "{way}: nothing goes there by itself");
        assert_eq!(item.server_session().as_deref(), Some("NEW"), "{way}: Discard takes the empty one away too");

        let mut item = try_again(dir.path(), &item);
        let (result, _) = attempt(&server, &config, &mut item).await;
        assert_eq!(result.as_ref().unwrap(), &UploadOutcome::Ready { session_id: "NEW".into() }, "{way}");
        assert_eq!(chunk_requests(&server, "primary").len(), 2, "{way}: the whole file");
        assert_eq!(created_with(&server), [reference.clone(), reference], "{way}: into that one, no third one");
    }
}

#[tokio::test]
async fn a_404_that_comes_again_after_the_question_ends_the_try() {
    // The create names the file, and a look at it is answered 404 all the same.
    for way in ["check", "look"] {
        let dir = tempfile::tempdir().unwrap();
        let named = || json!([{"id": "GONE", "role": "primary", "upload": {"chunk_size_bytes": 1_000, "total_chunks": 2, "received_chunks": [0, 1], "status": "assembling"}}]);
        let (server, config, mut item) = hears_404(way, dir.path(), move |_| {
            let mut there = fixture(THERE);
            there["recordings"] = named();
            Reply::json(200, there)
        });
        let (result, _) = attempt(&server, &config, &mut item).await;
        assert_eq!(result.as_ref().map_err(ToString::to_string).unwrap_err(), NOT_THERE, "{way}: not known to be deleted");
        assert_eq!(after_attempt(&mut item, way == "check", &result), AfterAttempt::Keep, "{way}");
        assert_eq!(item.state, states::FAILED, "{way}: it waits for the person, and doesn't ask on and on");
        assert_eq!(created_with(&server).len(), if way == "look" { 2 } else { 1 }, "{way}: asked about once");
    }
}

#[tokio::test]
async fn an_older_note_that_its_sound_was_there_never_takes_the_sound_at_try_again() {
    // All of it was there once (the app was closed before its own copy went), and the server cleaned it up since.
    let dir = tempfile::tempdir().unwrap();
    let call = recorded_call(dir.path(), 2_000);
    let first = call.client_ref.clone();
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_000)]).sessions(move |request, nth| match nth {
        0 => says(THERE, json!({"status": "completed"}), &[]),
        1 => says(DELETED, json!({}), &[]), // the person threw the empty one away meanwhile
        _ => {
            assert_ne!(request.json()["client_ref"], first.as_str());
            says(THERE, json!({"id": "NEW"}), &[("primary", "pending")])
        }
    });
    let config = config_of(&flow.config);
    let (server, stored) = flow.start();
    let mut item = PendingUpload { created_session_id: Some(SESSION_ID.into()), slots: vec![told("ready")], ..call };
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert_eq!((after_attempt(&mut item, false, &result), item.last_error.as_deref()), (AfterAttempt::Keep, Some(NOT_THERE)), "{result:?}");

    // Its row says that Try again uploads it, so it does.
    let mut item = try_again(dir.path(), &item);
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert_eq!((after_attempt(&mut item, false, &result), item.state.as_str()), (AfterAttempt::Keep, states::QUEUED), "{result:?}");
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert_eq!(result.unwrap(), UploadOutcome::Ready { session_id: "NEW".into() });
    assert_eq!(stored.lock().unwrap().values().flatten().count(), 2_000, "the whole file");
}

#[tokio::test]
async fn a_row_that_said_deleted_of_a_whole_recording_goes_at_try_again() {
    // The version before this one said so without asking what the server had of it.
    let dir = tempfile::tempdir().unwrap();
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_000)]).sessions(|_, _| says(DELETED, json!({}), &[("primary", "ready")]));
    let config = config_of(&flow.config);
    let (server, _) = flow.start();
    let row = PendingUpload { state: states::FAILED.into(), last_error: Some(DELETED_THERE.into()), deleted_there: true, created_session_id: Some(SESSION_ID.into()), slots: vec![told("assembling")], ..recorded_call(dir.path(), 2_000) };
    let mut item = try_again(dir.path(), &row);
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert!(matches!(result, Ok(UploadOutcome::Deleted { .. })), "{result:?}");
    assert_eq!(after_attempt(&mut item, false, &result), AfterAttempt::Remove, "no second recording of one that lies in the Trash whole");
    assert_eq!(created_with(&server), [row.client_ref]);
}

#[test]
fn the_row_of_an_upload_that_stopped_there_says_why_in_the_window_s_language() {
    use desktop_lib::words::{Words, accept, set};
    let row = |why: &str| UploadItem::from(&PendingUpload { last_error: Some(why.into()), ..PendingUpload::default() }).last_error;
    // These lines only, in a language that is written left to right: the tests beside this one go on in English.
    let lines = [
        (DELETED_THERE, "Binura na ang recording na ito. Pindutin ang Subukan ulit para i-upload ito."),
        (NOT_THERE, "Wala sa server ang buong audio nito. Pindutin ang Subukan ulit para i-upload ito."),
    ];
    set(accept("fil", lines.map(|(english, line)| (english.to_string(), line.to_string())).into()));
    let said = lines.map(|(english, _)| row(english));
    set(Words { language: "en".into(), ..Words::default() });
    assert_eq!(said, lines.map(|(_, line)| Some(line.to_string())), "lines the window sends");
    assert_eq!(lines.map(|(english, _)| row(english)), lines.map(|(english, _)| Some(english.to_string())));
}

/// A WhatsApp voice note brought in with Import (or a drop): its own title, the batch's client and language.
fn imported_note(dir: &Path, len: usize) -> PendingUpload {
    let primary = write_file(dir, "PTT-20261030-WA0003.opus", len, 77);
    let mut item = pending(dir, primary.clone());
    item.source_app = "voice_note".into();
    item.duration_ms = 0;
    item.primary_channels = 1;
    item.title = Some("PTT-20261030-WA0003".into());
    item.language = Some("ur".into());
    item.imported = true;
    item.sha256 = Some(file_sha256(&primary).unwrap().0);
    item
}

#[tokio::test]
async fn an_import_asks_the_server_to_skip_a_file_it_already_holds() {
    let dir = tempfile::tempdir().unwrap();
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 1_200)]);
    let config = config_of(&flow.config);
    let (server, _) = flow.start();
    let mut item = imported_note(dir.path(), 1_200);
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert!(matches!(result, Ok(UploadOutcome::Ready { .. })), "{result:?}");
    let body = server.requests_to("POST", "/api/sessions")[0].json();
    assert_eq!(body["skip_duplicate"], true);
    assert_eq!((body["title"].as_str(), body["language"].as_str()), (Some("PTT-20261030-WA0003"), Some("ur")));
    assert_eq!(body["artifacts"][0]["mime"], "audio/ogg");
    assert_acceptable_to_the_server(&body, &ACCEPTED);

    // A recording made here never sends the key: the server stores every recording, as before.
    let other = tempfile::tempdir().unwrap();
    let (server, _) = Flow::new(1_000, vec![Slot::fresh("primary", 500)]).start();
    upload(&api(&server), &recorded_call(other.path(), 500)).await.unwrap();
    assert!(server.requests_to("POST", "/api/sessions")[0].json().get("skip_duplicate").is_none());
}

/// Its row says when it will be ready, which needs the length of its sound; the server is told what it always was.
#[tokio::test]
async fn an_import_tells_the_window_how_long_its_sound_is_and_the_server_nothing_of_it() {
    let dir = tempfile::tempdir().unwrap();
    let mut item = imported_note(dir.path(), 500);
    assert_eq!(UploadItem::from(&item).duration_ms, 0, "a file that doesn't say");
    item.sound_ms = 252_000;
    assert_eq!(UploadItem::from(&item).duration_ms, 252_000);
    let (server, _) = Flow::new(1_000, vec![Slot::fresh("primary", 500)]).start();
    upload(&api(&server), &item).await.unwrap();
    let request = server.requests_to("POST", "/api/sessions")[0].json();
    assert!(request["artifacts"][0]["duration_ms"].is_null(), "{request}");
    // A queue saved before this was kept is read as ever.
    let mut old = serde_json::to_value(&item).unwrap();
    old.as_object_mut().unwrap().remove("sound_ms");
    assert_eq!(serde_json::from_value::<PendingUpload>(old).unwrap().sound_ms, 0);
}

#[tokio::test]
async fn a_duplicate_import_is_dropped_without_sending_anything_or_retrying() {
    let dir = tempfile::tempdir().unwrap();
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_000)]).sessions(|_, _| {
        Reply::json(409, json!({"message": "This file is already in the Library.", "code": "duplicate_recording", "session_id": "01JB8QDUP0000000000000000"}))
    });
    let config = config_of(&flow.config);
    let (server, _) = flow.start();
    let mut item = imported_note(dir.path(), 2_000);
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert_eq!(result.as_ref().unwrap(), &UploadOutcome::Duplicate);
    assert_eq!(result.as_ref().unwrap().session_id(), "");
    assert_eq!(server.requests_to("POST", "/api/sessions").len(), 1, "asked once, never again");
    assert!(chunk_requests(&server, "primary").is_empty());
    // The queue removes the item and its copy here; nothing is shown as failed.
    assert_eq!(after_attempt(&mut item, false, &result), AfterAttempt::Remove);
    assert_eq!((item.state.as_str(), item.attempts, item.last_error.as_deref()), (states::QUEUED, 0, None));
    delete_local_audio(&item);
    assert!(!dir.path().exists(), "no copy is kept");
}

#[tokio::test]
async fn another_conflict_on_an_import_is_still_an_error() {
    let dir = tempfile::tempdir().unwrap();
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 500)])
        .sessions(|_, _| Reply::json(409, json!({"message": "Too many open uploads.", "code": "too_many_open_uploads"})));
    let config = config_of(&flow.config);
    let (server, _) = flow.start();
    let mut item = imported_note(dir.path(), 500);
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert_eq!(result.as_ref().err().and_then(AppError::code), Some("too_many_open_uploads"));
    assert_eq!(after_attempt(&mut item, false, &result), AfterAttempt::Keep);
}

#[tokio::test]
async fn an_upload_reports_its_progress_chunk_by_chunk() {
    let dir = tempfile::tempdir().unwrap();
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 4_000)]);
    let config = config_of(&flow.config);
    let (server, _) = flow.start();
    let mut item = imported_note(dir.path(), 4_000);
    let (result, persisted) = attempt(&server, &config, &mut item).await;
    assert!(result.is_ok(), "{result:?}");
    let mut seen: Vec<u8> = persisted.iter().filter_map(|p| p.progress).collect();
    seen.dedup();
    assert_eq!(seen, [25, 50, 75, 100]);
    assert_eq!(UploadItem::from(&item).progress, Some(100));
    assert!(UploadItem::from(&item).imported);
    assert_eq!((upload_percent(0, 0), upload_percent(1, 3), upload_percent(5, 3)), (100, 33, 100));
}

#[test]
fn the_same_file_is_found_in_the_queue_by_its_checksum() {
    let dir = tempfile::tempdir().unwrap();
    let item = imported_note(dir.path(), 300);
    let sha = item.sha256.clone().unwrap();
    let queue = UploadQueue { items: vec![recorded_call(dir.path(), 300), item] };
    assert!(queue.holds_file(&sha));
    assert!(!queue.holds_file(&"0".repeat(64)), "recordings made here carry no checksum to match");
}

#[tokio::test]
async fn a_recording_deleted_while_it_is_verified_ends_the_upload() {
    let dir = tempfile::tempdir().unwrap();
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 500)]).sessions(|_, _| says(DELETED, json!({}), &[]));
    let config = config_of(&flow.config);
    let (server, _) = flow.start();
    let mut item = recorded_call(dir.path(), 500);
    item.state = states::VERIFYING.into();
    item.created_session_id = Some(SESSION_ID.into());
    item.slots = vec![desktop_lib::net::uploader::UploadSlot {
        id: "GONE".into(),
        role: "primary".into(),
        status: "assembling".into(),
        chunk_size_bytes: 1_000,
    }];
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert_eq!(result.unwrap(), UploadOutcome::Deleted { session_id: SESSION_ID.into() });
}

#[tokio::test]
async fn a_deleted_client_is_dropped_and_the_session_created_without_it() {
    let dir = tempfile::tempdir().unwrap();
    let session = {
        let mut s = fixture("session_created.json");
        s["recordings"] = json!([{"id": "REC-primary", "role": "primary", "upload": {"chunk_size_bytes": 1000, "total_chunks": 1, "received_chunks": [], "status": "pending"}}]);
        s
    };
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 600)]).sessions(move |r, _| {
        if r.json()["client_id"].is_null() {
            Reply::json(201, session.clone())
        } else {
            Reply::json(404, json!({"message": "Client not found.", "code": "client_not_found"}))
        }
    });
    let config = config_of(&flow.config);
    let (server, _) = flow.start();
    let mut item = recorded_call(dir.path(), 600);
    item.client_id = Some("01DELETEDCLIENT0000000000".into());
    item.picked_client = item.client_id.clone();
    let (result, persisted) = attempt(&server, &config, &mut item).await;
    assert!(matches!(result, Ok(UploadOutcome::Ready { .. })), "{result:?}");
    assert_eq!(server.requests_to("POST", "/api/sessions").len(), 2, "one retry without the client");
    let again = server.requests_to("POST", "/api/sessions")[1].json();
    assert!(again["client_id"].is_null() && again["client_picked"] == true, "its person picked one, so no caller and no rule picks another: {again}");
    assert_eq!(item.client_id, None);
    assert_eq!(persisted.first().map(|p| p.client_id.clone()), Some(None), "the cleared client is stored first");
}

#[tokio::test]
async fn a_deleted_client_is_also_dropped_when_finishing_an_open_session() {
    let dir = tempfile::tempdir().unwrap();
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 600)]).v1_1().finish(|r, nth| {
        if r.json()["client_id"].is_null() {
            let mut s = fixture("session_created.json");
            s["recordings"] = json!([{"id": "REC-primary", "role": "primary", "upload": {"chunk_size_bytes": 1000, "total_chunks": 1, "received_chunks": [], "status": "pending"}}]);
            Reply::json(200, s)
        } else {
            assert_eq!(nth, 0);
            Reply::json(404, json!({"message": "Client not found.", "code": "client_not_found"}))
        }
    });
    let config = config_of(&flow.config);
    let (server, _) = flow.start();
    let mut item = recorded_call(dir.path(), 600);
    item.server_session_id = Some(OPEN_ID.into());
    item.client_id = Some("01DELETEDCLIENT0000000000".into());
    let (result, _) = attempt(&server, &config, &mut item).await;
    assert!(result.is_ok(), "{result:?}");
    let finishes = server.requests_to("POST", &format!("/api/sessions/{OPEN_ID}/finish"));
    assert_eq!(finishes.len(), 2);
    assert!(
        finishes[1].json().get("client_id").is_some_and(Value::is_null),
        "the retry clears the stored client explicitly"
    );
}

#[tokio::test]
async fn a_clock_set_back_during_the_call_still_gives_an_end_after_the_start() {
    let dir = tempfile::tempdir().unwrap();
    let (server, _) = Flow::new(1_000, vec![Slot::fresh("primary", 500)]).start();
    let mut item = recorded_call(dir.path(), 500);
    item.started_at = "2026-10-24T09:00:00+00:00".into();
    item.ended_at = "2026-10-24T08:58:30+00:00".into();
    item.duration_ms = 8_000;
    upload(&api(&server), &item).await.unwrap();
    let request = server.requests_to("POST", "/api/sessions")[0].json();
    assert_eq!(request["ended_at"], "2026-10-24T09:00:08+00:00");
    assert_acceptable_to_the_server(&request, &ACCEPTED);
}

#[test]
fn the_declared_end_only_changes_when_it_lies_before_the_start() {
    assert_eq!(
        effective_ended_at("2026-10-24T09:00:00+00:00", "2026-10-24T09:10:00+00:00", 1),
        "2026-10-24T09:10:00+00:00"
    );
    assert_eq!(
        effective_ended_at("2026-10-24T09:00:00Z", "2026-10-24T08:00:00Z", 90_000),
        "2026-10-24T09:01:30+00:00"
    );
    assert_eq!(effective_ended_at("garbage", "also garbage", 5), "also garbage");
}

#[test]
fn every_imported_extension_maps_to_an_accepted_type() {
    for (name, mime) in [
        ("a.oga", "audio/ogg"),
        ("a.ogg", "audio/ogg"),
        ("a.opus", "audio/ogg"),
        ("a.aac", "audio/aac"),
        ("a.AMR", "audio/amr"),
        ("a.m4a", "audio/mp4"),
        ("a.mp4", "audio/mp4"),
        ("a.webm", "audio/webm"),
        ("a.wav", "audio/wav"),
        ("a.flac", "audio/flac"),
        ("a.mp3", "audio/mpeg"),
    ] {
        assert_eq!(mime_for(Path::new(name)).0, mime, "{name}");
        assert!(ACCEPTED.contains(&mime));
    }
}

/// A FLAC file header: the marker plus a STREAMINFO block (RFC 9639 §8.2), followed by junk frames.
fn flac_header(sample_rate: u32, channels: u8, total_samples: u64) -> Vec<u8> {
    let mut b = b"fLaC".to_vec();
    b.extend_from_slice(&[0x80, 0, 0, 34]); // last block, type 0, length 34
    b.extend_from_slice(&[0x10, 0x00, 0x10, 0x00]); // min/max block size 4096
    b.extend_from_slice(&[0, 0, 0, 0, 0, 0]); // min/max frame size unknown
    let bits = 15u64; // 16 bits per sample
    let packed: u64 = (u64::from(sample_rate) << 44) | (u64::from(channels - 1) << 41) | (bits << 36) | total_samples;
    b.extend_from_slice(&packed.to_be_bytes());
    b.extend_from_slice(&[0u8; 16]); // MD5
    b.extend_from_slice(&pseudo_random_bytes(300, 3));
    b
}

#[test]
fn the_flac_stream_info_is_read_from_the_header() {
    assert_eq!(flac_stream_info(&flac_header(44_100, 2, 441_000)), Some((44_100, 2, 441_000)));
    assert_eq!(flac_stream_info(&flac_header(16_000, 1, 0)), Some((16_000, 1, 0)));
    assert_eq!(flac_stream_info(b"ID3\x04 not a flac stream at all, padding padding"), None);
    assert_eq!(flac_stream_info(b"fLaC"), None);
}

#[tokio::test]
async fn imported_wav_and_flac_files_declare_what_their_headers_say() {
    let dir = tempfile::tempdir().unwrap();
    let wav = dir.path().join("note.wav");
    {
        let spec = hound::WavSpec { channels: 1, sample_rate: 8_000, bits_per_sample: 16, sample_format: hound::SampleFormat::Int };
        let mut writer = hound::WavWriter::create(&wav, spec).unwrap();
        for i in 0..12_000 {
            writer.write_sample((i % 100) as i16).unwrap();
        }
        writer.finalize().unwrap();
    }
    let flac = dir.path().join("note.flac");
    std::fs::write(&flac, flac_header(44_100, 2, 441_000)).unwrap();
    for (path, expected) in [(wav, (8_000, 1, 1_500)), (flac, (44_100, 2, 10_000))] {
        let size = std::fs::metadata(&path).unwrap().len();
        let (server, _) = Flow::new(5_000, vec![Slot::fresh("primary", size)]).start();
        let mut item = pending(dir.path(), path.clone());
        item.source_app = "voice_note".into();
        item.primary_channels = 1;
        item.duration_ms = 0;
        upload(&api(&server), &item).await.unwrap();
        let artifact = server.requests_to("POST", "/api/sessions")[0].json()["artifacts"][0].clone();
        assert_eq!(
            (artifact["sample_rate"].as_u64(), artifact["channels"].as_u64(), artifact["duration_ms"].as_u64()),
            (Some(expected.0), Some(expected.1), Some(expected.2)),
            "{}",
            path.display()
        );
    }
}

#[test]
fn the_queue_outcome_of_each_attempt() {
    let mut item = PendingUpload::default();
    let ok = |o: UploadOutcome| -> Result<UploadOutcome, AppError> { Ok(o) };
    let sid = || SESSION_ID.to_string();
    assert_eq!(after_attempt(&mut item, false, &ok(UploadOutcome::Ready { session_id: sid() })), AfterAttempt::Remove);
    let mut whole = PendingUpload { slots: vec![told("ready")], ..PendingUpload::default() };
    assert_eq!(after_attempt(&mut whole, false, &ok(UploadOutcome::Deleted { session_id: sid() })), AfterAttempt::Remove, "all of it was there");
    assert_eq!(after_attempt(&mut item, false, &ok(UploadOutcome::Duplicate)), AfterAttempt::Remove);

    let transient: Result<UploadOutcome, AppError> = Err(AppError::Network(desktop_lib::error::NetworkFailure { kind: desktop_lib::error::Connection::TimedOut, detail: "timed out".into() }));
    assert_eq!(after_attempt(&mut item, false, &transient), AfterAttempt::Keep);
    assert_eq!((item.state.as_str(), item.attempts), (states::QUEUED, 1));
    assert_eq!(after_attempt(&mut item, true, &transient), AfterAttempt::Keep);
    assert_eq!(item.state, states::VERIFYING, "a verifying item keeps checking its slots");

    let permanent: Result<UploadOutcome, AppError> = Err(AppError::Server {
        status: 413,
        message: "Payload Too Large".into(),
        code: Some("too_large".into()),
        retry_after_secs: None,
    });
    after_attempt(&mut item, false, &permanent);
    assert_eq!(item.state, states::FAILED);
    // The failure is kept in the app's words, never the server's text (D-135).
    assert_eq!(item.last_error.as_deref(), Some("This file is too large for the server."));

    let mut paired_out = PendingUpload::default();
    after_attempt(&mut paired_out, false, &Err(AppError::NotPaired));
    assert_eq!((paired_out.state.as_str(), paired_out.attempts), (states::QUEUED, 0), "unpairing is not the item's fault");

    let vanished: Result<UploadOutcome, AppError> = Err(AppError::Io(std::io::Error::from(std::io::ErrorKind::NotFound)));
    assert!(is_final_failure(vanished.as_ref().unwrap_err()));
}

#[test]
fn queue_entries_from_before_v1_1_load_as_queued() {
    let dir = tempfile::tempdir().unwrap();
    let path = dir.path().join("uploads.json");
    let legacy = json!({"items": [{
        "client_ref": "abc", "source_app": "zoom", "client_id": null,
        "started_at": "2026-10-24T09:00:00+00:00", "ended_at": "2026-10-24T09:10:00+00:00", "duration_ms": 600000,
        "dir": "recordings/abc", "primary": "recordings/abc/recording.flac", "primary_channels": 2,
        "mic_wav": null, "system_wav": null, "attempts": 2, "last_error": "Network error: x"
    }]});
    std::fs::write(&path, legacy.to_string()).unwrap();
    let item = &UploadQueue::load(&path).items[0];
    assert_eq!(item.state, states::QUEUED);
    assert_eq!((item.server_session_id.clone(), item.title.clone(), item.full_restarts), (None, None, 0));
    assert!(item.slots.is_empty());
    assert_eq!(item.id(), "abc");
}

#[test]
fn an_upload_row_names_its_recording_on_the_server_once_there_is_one() {
    // UX-08: Activity's group of uploads that didn't finish lists recordings; the row says which one it is.
    let mut item = pending(Path::new("data/recordings/9a1d"), PathBuf::from("data/recordings/9a1d/recording.flac"));
    assert!(serde_json::to_value(UploadItem::from(&item)).unwrap().get("sessionId").is_none(), "none yet: left out");
    item.created_session_id = Some("01JBSESSION".into());
    assert_eq!(serde_json::to_value(UploadItem::from(&item)).unwrap()["sessionId"], "01JBSESSION");
    item.server_session_id = Some("01JBLIVE".into());
    assert_eq!(UploadItem::from(&item).session_id.as_deref(), Some("01JBLIVE"), "the captions' session it finishes");
}

#[test]
fn an_upload_row_names_the_project_it_goes_into() {
    // An open project page lists its uploads as the Library does (Uploading 40%), so the row says its project.
    let mut item = pending(Path::new("data/recordings/9a1d"), PathBuf::from("data/recordings/9a1d/recording.flac"));
    item.client_id = None;
    assert!(serde_json::to_value(UploadItem::from(&item)).unwrap().get("clientId").is_none(), "no project: left out");
    item.client_id = Some("c-omar".into());
    assert_eq!(serde_json::to_value(UploadItem::from(&item)).unwrap()["clientId"], "c-omar");
}

#[test]
fn upload_items_for_the_ui_use_camel_case_and_a_stable_id() {
    let mut item = pending(Path::new("data/recordings/9a1d"), PathBuf::from("data/recordings/9a1d/recording.flac"));
    item.title = Some("Standup".into());
    item.state = states::VERIFYING.into();
    item.client_ref = "changed-after-a-lost-session".into();
    let ui = serde_json::to_value(UploadItem::from(&item)).unwrap();
    assert_eq!(
        ui,
        json!({"id": "9a1d", "sourceApp": "whatsapp", "title": "Standup", "startedAt": "2026-10-24T09:00:00+00:00",
               "durationMs": 2530000, "state": "verifying", "lastError": null, "attempts": 0, "imported": false, "progress": null, "heldFor": null})
    );
    let mut queue = UploadQueue { items: vec![item.clone(), item.clone()] };
    queue.items[1].state = states::FAILED.into();
    assert_eq!((queue.active(), queue.failed()), (1, 1));
}

fn report(id: &str) -> UsageReport {
    UsageReport {
        report_id: id.into(),
        use_case: "live_captions".into(),
        provider: "assemblyai".into(),
        session_id: Some(SESSION_ID.into()),
        streamed_ms: 61_000,
        channels: 2,
        ended_at: "2026-10-24T09:43:00Z".into(),
        grant_id: None,
    }
}

#[tokio::test]
async fn the_usage_queue_drains_accepted_duplicate_and_refused_reports_and_keeps_the_rest() {
    let server = MockServer::start(Router::new().route("POST", "/api/usage", |r, _| {
        match r.json()["report_id"].as_str().unwrap() {
            "r1" => Reply::json(201, fixture("server/usage_201.json")).into(),
            "r2" => Reply::json(200, fixture("server/usage_200_duplicate.json")).into(),
            "r3" => Reply::json(422, json!({"message": "The streamed ms field must not be greater than 86400000.", "code": "validation_failed"})).into(),
            _ => Action::Drop,
        }
    }));
    let reports: Vec<UsageReport> = ["r1", "r2", "r3", "r4", "r5"].iter().map(|id| report(id)).collect();
    let drain = drain_usage(&api(&server), &reports).await;
    assert_eq!(drain.done, ["r1", "r2", "r3"]);
    assert_eq!((drain.sent, drain.dropped), (2, 1));
    assert!(matches!(drain.stopped, Some(AppError::Network(_))), "{:?}", drain.stopped);
    assert_eq!(drain.usage.map(|u| u.month), Some("2026-10".to_string()));
    assert_eq!(server.requests().len(), 4, "r5 waits for the next cycle after r4 failed");

    let dir = tempfile::tempdir().unwrap();
    let path = dir.path().join("usage.json");
    let mut queue = UsageQueue { items: reports };
    queue.items.retain(|r| !drain.done.contains(&r.report_id));
    queue.save(&path).unwrap();
    let ids: Vec<String> = UsageQueue::load(&path).items.into_iter().map(|r| r.report_id).collect();
    assert_eq!(ids, ["r4", "r5"]);
}

#[tokio::test]
async fn an_unpaired_device_keeps_its_usage_reports() {
    let server = MockServer::start(Router::new().fixed("POST", "/api/usage", Reply::json(401, json!({"message": "Unauthenticated."}))));
    let drain = drain_usage(&api(&server), &[report("r1")]).await;
    assert!(drain.done.is_empty());
    assert!(matches!(drain.stopped, Some(AppError::NotPaired)));
}

#[test]
fn the_usage_queue_is_capped_and_ignores_repeats() {
    let mut queue = UsageQueue::default();
    for n in 0..(UsageQueue::CAP + 20) {
        queue.push(report(&format!("r{n}")));
    }
    queue.push(report("r100"));
    assert_eq!(queue.items.len(), UsageQueue::CAP);
    assert_eq!(queue.items[0].report_id, "r20", "the oldest reports go first");
    assert_eq!(queue.items.last().unwrap().report_id, format!("r{}", UsageQueue::CAP + 19));
}

#[test]
fn a_report_names_its_grant_only_when_its_token_had_one() {
    // API 2.0.0-bx: `grant_id` is sent when known, left out otherwise (the server then matches the report by time).
    let sent = serde_json::to_value(report("r1")).unwrap();
    assert!(sent.get("grant_id").is_none(), "{sent}");
    let named = UsageReport { grant_id: Some("01JGRANT00000000000000000A".into()), ..report("r2") };
    assert_eq!(serde_json::to_value(&named).unwrap()["grant_id"], "01JGRANT00000000000000000A");
    // A queue written before it reads as before, and keeps the grant once there is one.
    let dir = tempfile::tempdir().unwrap();
    let path = dir.path().join("usage.json");
    std::fs::write(&path, serde_json::to_vec(&json!({"items": [serde_json::to_value(report("r1")).unwrap()]})).unwrap()).unwrap();
    let mut queue = UsageQueue::load(&path);
    assert_eq!(queue.items[0].grant_id, None);
    queue.push(named.clone());
    queue.save(&path).unwrap();
    assert_eq!(UsageQueue::load(&path).items[1], named);
}

#[test]
fn a_streaming_run_s_checkpoint_gives_way_to_its_final_report_and_one_a_crash_left_is_queued_at_the_next_start() {
    // API 2.0.0-bx: `streaming.json` holds each streaming run's report as it would be sent now, by report_id. One
    // account throughout here (none named: the one signed in); owner.rs tests a sign-in as someone else.
    let dir = tempfile::tempdir().unwrap();
    let data = dir.path();
    let (points, usage) = (data.join("streaming.json"), data.join("usage.json"));
    let (earlier, this) = ("start-before-the-crash", "start-now");
    let so_far = |id: &str, streamed_ms: u64, grant: &str| UsageReport { streamed_ms, grant_id: Some(grant.into()), ..report(id) };
    // A run of the start a crash ended kept two checkpoints: the second replaced the first.
    keep_checkpoint(data, so_far("run-a", 30_000, "G1"), None, false, earlier).unwrap();
    keep_checkpoint(data, so_far("run-a", 60_000, "G1"), None, false, earlier).unwrap();
    // A run of this start streams on.
    keep_checkpoint(data, so_far("run-b", 30_000, "G2"), None, false, this).unwrap();
    let kept = StreamingCheckpoints::load(&points);
    assert_eq!(kept.items.keys().collect::<Vec<_>>(), ["run-a", "run-b"]);
    assert_eq!(kept.items["run-a"].report.streamed_ms, 60_000);

    // The start: the crashed run's last checkpoint is its report, under its own report_id and grant; this start's stays.
    assert_eq!(recover_checkpoints(data, this, None).unwrap(), 1);
    assert_eq!(UsageQueue::load(&usage).items, [so_far("run-a", 60_000, "G1")]);
    assert_eq!(StreamingCheckpoints::load(&points).items.keys().collect::<Vec<_>>(), ["run-b"]);
    assert_eq!(recover_checkpoints(data, this, None).unwrap(), 0, "nothing more, and never a run still streaming");

    // This start's run ends: its final report is queued and its checkpoint dropped, in one step.
    finish_report(data, so_far("run-b", 45_000, "G2"), None, None, false).unwrap();
    let queued: Vec<(String, u64)> = UsageQueue::load(&usage).items.into_iter().map(|r| (r.report_id, r.streamed_ms)).collect();
    assert_eq!(queued, [("run-a".to_string(), 60_000), ("run-b".to_string(), 45_000)]);
    assert!(StreamingCheckpoints::load(&points).items.is_empty());

    // A crash between the two writes: the final report and its checkpoint, one report_id; the final one is sent, once.
    keep_checkpoint(data, so_far("run-c", 30_000, "G3"), None, false, earlier).unwrap();
    let mut queue = UsageQueue::load(&usage);
    queue.push(so_far("run-c", 31_000, "G3"));
    queue.save(&usage).unwrap();
    assert_eq!(recover_checkpoints(data, this, None).unwrap(), 1);
    let run_c: Vec<u64> = UsageQueue::load(&usage).items.into_iter().filter(|r| r.report_id == "run-c").map(|r| r.streamed_ms).collect();
    assert_eq!(run_c, [31_000]);
    assert!(StreamingCheckpoints::load(&points).items.is_empty());

    // A report with no checkpoint (a grant never used) writes no checkpoint file.
    let fresh = tempfile::tempdir().unwrap();
    let data = fresh.path();
    finish_report(data, UsageReport { streamed_ms: 0, ..so_far("unused", 0, "G4") }, None, None, false).unwrap();
    assert!(!data.join("streaming.json").exists() && UsageQueue::load(&data.join("usage.json")).items.len() == 1);
    assert_eq!(recover_checkpoints(data, this, None).unwrap(), 0, "no file: nothing to recover");
}

#[tokio::test]
async fn the_discard_queue_deletes_sessions_and_treats_404_as_done() {
    let server = MockServer::start(
        Router::new()
            .fixed("DELETE", "/api/sessions/S1", Reply::empty(204))
            .fixed("DELETE", "/api/sessions/S2", Reply::json(404, fixture("server/sessions_finish_404.json")))
            .fixed("DELETE", "/api/sessions/S3", Reply::json(503, json!({"message": "Service Unavailable"}))),
    );
    let ids: Vec<String> = ["S1", "S2", "S3", "S4"].iter().map(|s| s.to_string()).collect();
    let drain = drain_discards(&api(&server), &ids).await;
    assert_eq!(drain.done, ["S1", "S2"]);
    assert!(matches!(drain.stopped, Some(AppError::Server { status: 503, .. })));
    assert_eq!(server.requests().len(), 3);

    let mut queue = DiscardQueue::default();
    for id in ["S3", "S3", "", "S4"] {
        queue.push(id.to_string());
    }
    assert_eq!(queue.items, ["S3", "S4"]);
}

// ---- The end of a call (contract 2.0.0-z) -------------------------------------------------------------------------

fn end(id: &str) -> CallEnd {
    CallEnd { session_id: id.into(), ended_at: "2026-11-26T09:40:12.345Z".into(), duration_ms: 125_000 }
}

#[tokio::test]
async fn ends_of_calls_are_sent_and_404_409_422_drop_them_while_5xx_waits_for_the_next_cycle() {
    let server = MockServer::start(
        Router::new()
            .fixed("PATCH", "/api/sessions/E1", Reply::json(200, json!({"data": {"id": "E1"}})))
            .fixed("PATCH", "/api/sessions/E2", Reply::json(409, json!({"error": "not_recording", "message": "This recording isn't being recorded."})))
            .fixed("PATCH", "/api/sessions/E3", Reply::json(404, fixture("server/sessions_finish_404.json")))
            .fixed("PATCH", "/api/sessions/E4", Reply::json(422, json!({"message": "The ended at field must be a valid date."})))
            .fixed("PATCH", "/api/sessions/E5", Reply::json(503, json!({"message": "Service Unavailable"}))),
    );
    let ends: Vec<CallEnd> = ["E1", "E2", "E3", "E4", "E5", "E6"].iter().map(|id| end(id)).collect();
    let drain = drain_ends(&api(&server), &ends).await;
    assert_eq!(drain.done, ["E1", "E2", "E3", "E4"], "stored, or refused for good");
    assert!(matches!(drain.stopped, Some(AppError::Server { status: 503, .. })), "{:?}", drain.stopped);
    assert_eq!(server.requests().len(), 5, "E6 waits for the next cycle after E5 failed");
    assert_eq!(server.requests()[0].json(), json!({"ended_at": "2026-11-26T09:40:12.345Z", "duration_ms": 125000}));

    // What stays queued is what wasn't done; on disk as ends.json.
    let dir = tempfile::tempdir().unwrap();
    let path = dir.path().join("ends.json");
    let mut queue = EndQueue { items: ends };
    queue.items.retain(|e| !drain.done.contains(&e.session_id));
    queue.save(&path).unwrap();
    let left: Vec<String> = EndQueue::load(&path).items.into_iter().map(|e| e.session_id).collect();
    assert_eq!(left, ["E5", "E6"]);
}

#[tokio::test]
async fn an_end_refused_for_good_never_blocks_the_ends_behind_it() {
    // A 403 (the role changed to viewer) or a 400 is dropped, as a usage report is; 429 and 408 wait like a 5xx.
    let server = MockServer::start(
        Router::new()
            .fixed("PATCH", "/api/sessions/F1", Reply::json(403, json!({"message": "This action is unauthorized."})))
            .fixed("PATCH", "/api/sessions/F2", Reply::json(400, json!({"message": "Bad request."})))
            .fixed("PATCH", "/api/sessions/F3", Reply::json(200, json!({"data": {"id": "F3"}})))
            .fixed("PATCH", "/api/sessions/F4", Reply::json(429, json!({"message": "Too Many Attempts."}))),
    );
    let ends: Vec<CallEnd> = ["F1", "F2", "F3", "F4", "F5"].iter().map(|id| end(id)).collect();
    let drain = drain_ends(&api(&server), &ends).await;
    assert_eq!(drain.done, ["F1", "F2", "F3"]);
    assert!(matches!(drain.stopped, Some(AppError::Server { status: 429, .. })), "{:?}", drain.stopped);
    assert_eq!(server.requests().len(), 4, "F5 waits for the next cycle");
}

#[tokio::test]
async fn an_older_server_answers_the_end_with_200_and_the_entry_goes() {
    // Today's live server validates only the keys it knows and answers 200 with the item, storing nothing: no gate.
    let server = MockServer::start(Router::new().fixed("PATCH", "/api/sessions/OLD", Reply::json(200, json!({"data": {"id": "OLD", "title": null}}))));
    let drain = drain_ends(&api(&server), &[end("OLD")]).await;
    assert_eq!(drain.done, ["OLD"]);
    assert!(drain.stopped.is_none());
}

#[tokio::test]
async fn an_unpaired_device_keeps_its_ends_of_calls() {
    let server = MockServer::start(Router::new().fixed("PATCH", "/api/sessions/E1", Reply::json(401, json!({"message": "Unauthenticated."}))));
    let drain = drain_ends(&api(&server), &[end("E1")]).await;
    assert!(drain.done.is_empty());
    assert!(matches!(drain.stopped, Some(AppError::NotPaired)));
}

#[test]
fn the_end_queue_keeps_the_first_end_of_each_session() {
    let mut queue = EndQueue::default();
    queue.push(end("E1"));
    queue.push(CallEnd { duration_ms: 1, ..end("E1") });
    queue.push(end(""));
    queue.push(end("E2"));
    assert_eq!(queue.items.iter().map(|e| (e.session_id.as_str(), e.duration_ms)).collect::<Vec<_>>(), [("E1", 125_000), ("E2", 125_000)]);
}

// ---- Retry all (BE-03) --------------------------------------------------------------------------------------------

#[test]
fn retry_all_puts_back_every_failed_upload_of_this_account_and_nothing_else() {
    use desktop_lib::owner::Owner;
    let me = Owner::new("https://ledger.example.test", Some("ayesha@example.test"));
    let other = Owner::new("https://ledger.example.test", Some("sara@example.test"));
    let item = |name: &str, state: &str, owner: Option<&Owner>| PendingUpload {
        dir: PathBuf::from(format!("/tmp/recordings/{name}")),
        state: state.into(),
        attempts: 4,
        full_restarts: 1,
        last_error: Some("The server could not verify this upload.".into()),
        owner: owner.cloned(),
        ..PendingUpload::default()
    };
    let mut queue = UploadQueue {
        items: vec![item("a", "failed", None), item("b", "failed", Some(&me)), item("c", "uploading", None), item("d", "failed", Some(&other))],
    };
    assert_eq!(queue.retry_failed(Some(&me)), 2, "mine and the ones made before accounts; not Sara's, not one on its way");
    let by = |id: &str| queue.items.iter().find(|i| i.id() == id).unwrap().clone();
    for id in ["a", "b"] {
        let i = by(id);
        assert_eq!((i.state.as_str(), i.attempts, i.full_restarts, i.last_error.as_deref()), ("queued", 0, 0, None), "{id}: as its own Retry does");
    }
    assert_eq!(by("c").state, "uploading");
    assert_eq!(by("d").state, "failed", "another account's stays as it is");
    assert_eq!(queue.retry_failed(Some(&me)), 0, "nothing failed of mine: nothing to do");
}

// ---- Whose recording it is (v1.5) ------------------------------------------------------------------------------

#[tokio::test]
async fn a_recording_made_under_one_account_is_not_sent_after_another_signs_in() {
    use desktop_lib::net::sync::paths;
    use desktop_lib::owner::{Owner, hand_over};

    let data = tempfile::tempdir().unwrap();
    let recording = data.path().join("recordings").join("r1");
    std::fs::create_dir_all(&recording).unwrap();
    let primary = write_file(&recording, "recording.flac", 2_500, 7);
    let (server, _) = Flow::new(1_000, vec![Slot::fresh("primary", 2_500)]).start();
    let ayesha = Owner::new(&server.base_url(), Some("ayesha@example.test"));
    let sara = Owner::new(&server.base_url(), Some("sara@example.test"));
    ayesha.save(data.path()).unwrap();
    UploadQueue { items: vec![pending(&recording, primary)] }.save(&paths::uploads(data.path())).unwrap();

    // Ayesha signs out, Sara signs in on the same computer: the upload worker sends what `sendable` gives it.
    assert!(hand_over(data.path(), Some(&ayesha), &sara, true).unwrap());
    let queue = UploadQueue::load(&paths::uploads(data.path()));
    assert!(queue.sendable(Some(&sara)).is_empty(), "Ayesha's recording does not go into Sara's library");
    assert_eq!(queue.ui_items(Some(&sara))[0].held_for.as_deref(), Some("ayesha@example.test"));
    assert_eq!(queue.held(Some(&sara)), 1);
    for id in queue.sendable(Some(&sara)) {
        let mut item = queue.items.iter().find(|i| i.id() == id).unwrap().clone();
        let _ = upload_with(&api(&server), &ServerConfig::default(), &mut item, UploadTiming::default(), &|_: &PendingUpload| {}).await;
    }
    assert!(server.requests().is_empty(), "nothing was sent");

    // Ayesha signs in again: it goes up as hers.
    assert!(hand_over(data.path(), Some(&sara), &ayesha, true).unwrap());
    let queue = UploadQueue::load(&paths::uploads(data.path()));
    assert_eq!(queue.sendable(Some(&ayesha)), ["r1"]);
    assert_eq!(queue.ui_items(Some(&ayesha))[0].held_for, None);
    assert_eq!(upload(&api(&server), &queue.items[0]).await.unwrap(), SESSION_ID);
}

#[tokio::test]
async fn a_recording_of_a_sign_in_whose_account_was_never_read_is_not_sent_after_anyone_signs_in() {
    use desktop_lib::net::sync::paths;
    use desktop_lib::owner::{Owner, hand_over, sign_in_ends};

    let data = tempfile::tempdir().unwrap();
    let recording = data.path().join("recordings").join("r1");
    std::fs::create_dir_all(&recording).unwrap();
    let primary = write_file(&recording, "recording.flac", 2_500, 7);
    let (server, _) = Flow::new(1_000, vec![Slot::fresh("primary", 2_500)]).start();
    let unknown = Owner::new(&server.base_url(), None);
    let sara = Owner::new(&server.base_url(), Some("sara@example.test"));
    // An install from before v1.5 (or a sign-in the server could not tell): only the server is known.
    unknown.save(data.path()).unwrap();
    UploadQueue { items: vec![pending(&recording, primary)] }.save(&paths::uploads(data.path())).unwrap();

    // Sara signs in: whose the recording is can't be told, so it never goes into her library.
    sign_in_ends(data.path(), Some(&unknown)).unwrap();
    assert!(!hand_over(data.path(), Some(&unknown), &sara, true).unwrap());
    let queue = UploadQueue::load(&paths::uploads(data.path()));
    assert!(queue.sendable(Some(&sara)).is_empty());
    assert_eq!(queue.held(Some(&sara)), 1);
    for id in queue.sendable(Some(&sara)) {
        let mut item = queue.items.iter().find(|i| i.id() == id).unwrap().clone();
        let _ = upload_with(&api(&server), &ServerConfig::default(), &mut item, UploadTiming::default(), &|_: &PendingUpload| {}).await;
    }
    // The next sign-in's account can't be read: not taken for a server without accounts either.
    sign_in_ends(data.path(), Some(&sara)).unwrap();
    hand_over(data.path(), Some(&sara), &unknown, false).unwrap();
    assert!(UploadQueue::load(&paths::uploads(data.path())).sendable(Some(&unknown)).is_empty());
    assert!(server.requests().is_empty(), "nothing was sent");

    // The server answers that it has no accounts: the recording is its one account's, and goes.
    hand_over(data.path(), Some(&unknown), &unknown, true).unwrap();
    let queue = UploadQueue::load(&paths::uploads(data.path()));
    assert_eq!(queue.sendable(Some(&unknown)), ["r1"]);
    assert_eq!(upload(&api(&server), &queue.items[0]).await.unwrap(), SESSION_ID);
}

#[test]
fn a_stored_copy_keeps_the_owner_a_sign_in_stamped_while_it_was_on_its_way() {
    use desktop_lib::owner::Owner;
    let ayesha = Owner::new("https://ledger.example.test", Some("ayesha@example.test"));
    let unknown = Owner::new("https://ledger.example.test", None);
    let item = |name: &str, owner: Option<&Owner>| PendingUpload { dir: PathBuf::from(format!("/tmp/recordings/{name}")), owner: owner.cloned(), ..PendingUpload::default() };
    // The upload worker took its copy before Sara signed in; the hand-over stamped the stored one as Ayesha's meanwhile.
    let mut queue = UploadQueue { items: vec![item("r1", Some(&ayesha)), item("r2", Some(&unknown))] };
    let mut copy = item("r1", None);
    copy.state = states::UPLOADING.into();
    copy.progress = Some(40);
    assert!(queue.replace(&copy));
    assert_eq!(queue.items[0].owner.as_ref(), Some(&ayesha), "the stamp stays");
    assert_eq!((queue.items[0].state.as_str(), queue.items[0].progress), (states::UPLOADING, Some(40)), "the rest is the copy's");
    assert!(queue.sendable(Some(&Owner::new("https://ledger.example.test", Some("sara@example.test")))).is_empty(), "so it never goes as Sara's");
    // An account not known stays so as well; a copy's own owner is kept where the stored one has none.
    assert!(queue.replace(&item("r2", None)));
    assert_eq!(queue.items[1].owner.as_ref(), Some(&unknown));
    let mut plain = UploadQueue { items: vec![item("r3", None)] };
    assert!(plain.replace(&item("r3", Some(&ayesha))));
    assert_eq!(plain.items[0].owner.as_ref(), Some(&ayesha));
    // One discarded meanwhile is not brought back.
    assert!(!queue.replace(&item("gone", None)));
    assert_eq!(queue.items.len(), 2);
}

#[test]
fn an_upload_round_sends_nothing_more_once_someone_signed_in_or_out() {
    use desktop_lib::owner::{Owner, SignedInSince};
    let ayesha = Owner::new("https://ledger.example.test", Some("ayesha@example.test"));
    let sara = Owner::new("https://ledger.example.test", Some("sara@example.test"));
    let unknown = Owner::new("https://ledger.example.test", None);
    let item = |name: &str, owner: Option<&Owner>| PendingUpload { dir: PathBuf::from(format!("/tmp/recordings/{name}")), owner: owner.cloned(), ..PendingUpload::default() };
    let queue = UploadQueue { items: vec![item("mine", None), item("hers", Some(&ayesha)), item("unknown", Some(&unknown))] };
    let to_upload = |id: &str, asked: u64, now: u64, current: &Owner| queue.to_upload(id, asked, now, Some(current)).map(|i| i.map(|i| i.id()));
    // A round read in sign-in 4 as Ayesha, still the one here: her own and the account's here.
    assert_eq!(to_upload("mine", 4, 4, &ayesha), Ok(Some("mine".to_string())));
    assert_eq!(to_upload("hers", 4, 4, &ayesha), Ok(Some("hers".to_string())));
    // Stamped as someone else's since, of an account never read, or gone: skipped.
    assert_eq!(to_upload("hers", 4, 4, &sara), Ok(None));
    assert_eq!(to_upload("unknown", 4, 4, &sara), Ok(None));
    assert_eq!(to_upload("unknown", 4, 4, &unknown), Ok(None));
    assert_eq!(to_upload("gone", 4, 4, &ayesha), Ok(None));
    // Someone signed in or out since (sign-in 5 here): the round ends, whatever the item.
    for id in ["mine", "hers", "unknown", "gone"] {
        assert_eq!(to_upload(id, 4, 5, &ayesha), Err(SignedInSince), "{id}");
    }
}

// ---- The server holds the work (v1.6, P2.7) --------------------------------------------------------------------

/// `503 maintenance` with `Retry-After`, as docs/API.md "Updates, announcements and maintenance" sends it.
fn maintenance_reply() -> Reply {
    Reply::json(503, json!({"message": "EchoLedger is in maintenance until 11:00.", "code": "maintenance", "until": "2026-11-09T11:00:00+00:00"})).header("Retry-After", "120")
}

#[tokio::test]
async fn maintenance_during_an_upload_stops_at_once_and_the_recording_waits_unfailed() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 2_500, 41);
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_500)]).inject(|index, _| (index == 1).then(maintenance_reply));
    let (server, _) = flow.start();
    let started = std::time::Instant::now();
    let mut item = pending(dir.path(), primary);
    let result = upload(&api(&server), &item).await.map(|session_id| UploadOutcome::Ready { session_id });
    let error = result.as_ref().unwrap_err();
    assert_eq!(error.hold(), Some(desktop_lib::error::ServerHold::Maintenance));
    assert_eq!(error.retry_after_secs(), Some(120));
    assert_eq!(chunk_requests(&server, "primary").len(), 2, "chunk 0, then chunk 1 once: no retries during maintenance");
    assert!(started.elapsed() < Duration::from_secs(2), "no back-off waits: the queue holds instead");
    assert!(!is_final_failure(error));
    assert_eq!(after_attempt(&mut item, false, &result), AfterAttempt::Keep);
    assert_eq!(item.state, states::QUEUED, "it waits, it did not fail");
    assert!(!item.is_failed());
    assert_eq!(item.attempts, 0, "maintenance is not a try");
    assert_eq!(item.last_error, None, "nothing to show as an error");
}

#[tokio::test]
async fn a_refused_version_keeps_the_recording_waiting_and_sends_no_audio() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 2_000, 42);
    let mut flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_000)]);
    flow.session_reply = Some(Reply::json(426, json!({"message": "Please update EchoLedger to 1.6.0 or later.", "code": "update_required", "minimum": "1.6.0", "url": "https://x.test/downloads"})));
    let (server, _) = flow.start();
    let mut item = pending(dir.path(), primary);
    let result = upload(&api(&server), &item).await.map(|session_id| UploadOutcome::Ready { session_id });
    let error = result.as_ref().unwrap_err();
    assert_eq!(error.hold(), Some(desktop_lib::error::ServerHold::UpdateRequired));
    assert!(!error.is_permanent(), "the same upload goes through after the update");
    assert!(chunk_requests(&server, "primary").is_empty());
    assert_eq!(after_attempt(&mut item, false, &result), AfterAttempt::Keep);
    assert_eq!((item.state.as_str(), item.attempts, item.last_error.as_deref()), (states::QUEUED, 0, None));
    // The same answer to an upload that was verifying keeps it verifying.
    let mut verifying = item.clone();
    verifying.state = states::VERIFYING.into();
    after_attempt(&mut verifying, true, &result);
    assert_eq!(verifying.state, states::VERIFYING);
}

#[tokio::test]
async fn maintenance_stops_the_usage_and_discard_drains_without_dropping_anything() {
    let server = MockServer::start(
        Router::new()
            .fixed("POST", "/api/usage", maintenance_reply())
            .fixed("DELETE", "/api/sessions/S1", Reply::json(426, json!({"message": "Update", "code": "update_required"}))),
    );
    let drain = drain_usage(&api(&server), &[report("r1"), report("r2")]).await;
    assert!(drain.done.is_empty() && drain.dropped == 0, "nothing is dropped while the server holds");
    assert_eq!(drain.stopped.as_ref().and_then(AppError::hold), Some(desktop_lib::error::ServerHold::Maintenance));
    assert_eq!(server.requests_to("POST", "/api/usage").len(), 1, "r2 waits too");
    let discards = drain_discards(&api(&server), &["S1".to_string(), "S2".to_string()]).await;
    assert!(discards.done.is_empty(), "a refused version deletes nothing yet, and forgets nothing");
    assert_eq!(discards.stopped.as_ref().and_then(AppError::hold), Some(desktop_lib::error::ServerHold::UpdateRequired));
}

#[tokio::test]
async fn a_call_rule_s_session_is_deleted_then_erased_from_the_trash_and_kept_queued_while_the_trash_is_out_of_reach() {
    use desktop_lib::net::uploader::{PurgeSet, drain_discards_erasing};
    // Contract 2.0.0-w (decision 25): DELETE /api/sessions/{id} only moves it to the Trash for 48 h; DELETE /api/bin/{id}
    // erases it. A session already gone (404) or already erased (404) counts as done.
    let server = MockServer::start(
        Router::new()
            .fixed("DELETE", "/api/sessions/R1", Reply::empty(204))
            .fixed("DELETE", "/api/bin/R1", Reply::empty(204))
            .fixed("DELETE", "/api/sessions/R2", Reply::json(404, json!({"message": "Not found."})))
            .fixed("DELETE", "/api/bin/R2", Reply::json(404, json!({"message": "Not found."})))
            .fixed("DELETE", "/api/sessions/D1", Reply::empty(204))
            .fixed("DELETE", "/api/sessions/R3", Reply::empty(204))
            .fixed("DELETE", "/api/bin/R3", Reply::json(503, json!({"message": "Service Unavailable"}))),
    );
    let mut purge = PurgeSet::default();
    for id in ["R1", "R2", "R3"] {
        purge.add(id);
    }
    purge.add("R1");
    assert_eq!(purge.items, ["R1", "R2", "R3"], "once each");
    let ids: Vec<String> = ["R1", "R2", "D1", "R3"].iter().map(|s| s.to_string()).collect();
    let drain = drain_discards_erasing(&api(&server), &ids, &purge).await;
    assert_eq!(drain.done, ["R1", "R2", "D1"]);
    assert_eq!(drain.erased, ["R1", "R2"]);
    assert!(server.requests_to("DELETE", "/api/bin/D1").is_empty(), "a plain discard stays in the Trash for the server's hours");
    assert!(drain.stopped.is_some(), "R3 waits: deleted again next time (404) and erased then");
    let order: Vec<String> = server.requests().iter().map(|r| r.path().to_string()).collect();
    assert_eq!(order, ["/api/sessions/R1", "/api/bin/R1", "/api/sessions/R2", "/api/bin/R2", "/api/sessions/D1", "/api/sessions/R3", "/api/bin/R3"]);
}

#[tokio::test]
async fn a_rule_s_deletion_after_a_switch_mid_recording_waits_for_the_recording_s_account_and_goes_with_its_token() {
    use desktop_lib::call_rules;
    use desktop_lib::net::sync::paths;
    use desktop_lib::net::uploader::{DiscardQueue, PurgeSet, with_purges};
    use desktop_lib::owner::{self, DeleteFor, Owner, SignIn};
    // A call recorded while Ayesha was signed in; Sara signs in during it, and a contact's "Don't record" drops it.
    // Its server session is Ayesha's: never deleted with Sara's token, and deleted (and erased from the Trash) with
    // Ayesha's once she signs in again.
    let server = MockServer::start(Router::new().fixed("DELETE", "/api/sessions/S-AYESHA", Reply::empty(204)).fixed("DELETE", "/api/bin/S-AYESHA", Reply::empty(204)));
    let url = server.base_url();
    let data = tempfile::tempdir().unwrap();
    let dir = data.path();
    let (ayesha, sara) = (Owner::new(&url, Some("ayesha@example.test")), Owner::new(&url, Some("sara@example.test")));
    ayesha.save(dir).unwrap();
    let recording = paths::recordings(dir).join("rec-ayesha");
    std::fs::create_dir_all(&recording).unwrap();
    std::fs::write(recording.join("recording.flac"), vec![1u8; 4096]).unwrap();
    // The recording started in Ayesha's sign-in (number 0); Sara's (number 1) replaced it during the call.
    let started = SignIn { number: 0, signed_in: true, owner: Some(ayesha.clone()) };
    owner::hand_over(dir, Some(&ayesha), &sara, true).unwrap();
    let now = SignIn { number: 1, signed_in: true, owner: Some(sara.clone()) };
    let lock = Mutex::new(());
    call_rules::drop_recording(dir, &recording, &["S-AYESHA".to_string()], &lock, || owner::delete_for(Some(&started), &now, Some(&ayesha), Some(&sara))).unwrap();
    assert_eq!(owner::delete_for(Some(&started), &now, Some(&ayesha), Some(&sara)), DeleteFor::Held(ayesha.clone()));
    let to_delete = || with_purges(DiscardQueue::load(&paths::discards(dir)).items, &PurgeSet::load(&paths::purges(dir)), &owner::held_sessions(dir));
    assert!(to_delete().is_empty(), "Sara's round deletes nothing of Ayesha's");
    let sara_api = ApiClient::new(&url, &[], Some("tok-sara".into())).unwrap();
    let drain = desktop_lib::net::uploader::drain_discards_erasing(&sara_api, &to_delete(), &PurgeSet::load(&paths::purges(dir))).await;
    assert!(drain.done.is_empty() && server.requests().is_empty(), "nothing sent with Sara's token");
    owner::hand_over(dir, Some(&sara), &ayesha, true).unwrap();
    assert_eq!(to_delete(), ["S-AYESHA"]);
    let ayesha_api = ApiClient::new(&url, &[], Some("tok-ayesha".into())).unwrap();
    let drain = desktop_lib::net::uploader::drain_discards_erasing(&ayesha_api, &to_delete(), &PurgeSet::load(&paths::purges(dir))).await;
    assert_eq!((drain.done, drain.erased), (vec!["S-AYESHA".to_string()], vec!["S-AYESHA".to_string()]));
    let sent: Vec<(String, Option<String>)> = server.requests().iter().map(|r| (r.path().to_string(), r.header("authorization").map(str::to_string))).collect();
    let with_ayesha = |path: &str| (path.to_string(), Some("Bearer tok-ayesha".to_string()));
    assert_eq!(sent, [with_ayesha("/api/sessions/S-AYESHA"), with_ayesha("/api/bin/S-AYESHA")], "only with Ayesha's token");
}

// ---- The storage is full (contract 2.0.0-al, STO-C): the recording stays here and waits for room ------------------

fn storage_full_body(code: &str, limit: Option<&str>) -> Value {
    let mut body = json!({"message": "Storage full: new recordings can't be saved to your account. Free up space or get more storage.", "code": code,
        "used_bytes": 2147483648u64, "total_bytes": 2147483648u64, "incoming_bytes": 2500, "level": "full", "full_device_days": 7,
        "actions": ["free_up", "get_more"]});
    if let Some(limit) = limit {
        body["limit"] = json!(limit);
    }
    body
}

fn space(level: &str, total: Option<u64>, free: Option<u64>) -> desktop_lib::storage::StorageSpace {
    desktop_lib::storage::StorageSpace { level: level.into(), total_bytes: total, free_bytes: free, ..Default::default() }
}

#[tokio::test]
async fn a_full_storage_during_an_upload_stops_at_once_and_keeps_the_recording_unfailed() {
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 2_500, 43);
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_500)]).inject(|index, _| (index == 1).then(|| Reply::json(507, storage_full_body("storage_full", Some("storage_bytes")))));
    let (server, _) = flow.start();
    let started = std::time::Instant::now();
    let mut item = pending(dir.path(), primary.clone());
    let result = upload(&api(&server), &item).await.map(|session_id| UploadOutcome::Ready { session_id });
    let error = result.as_ref().unwrap_err();
    assert!(error.is_storage_full());
    assert_eq!(chunk_requests(&server, "primary").len(), 2, "chunk 0, then chunk 1 once: a 507 is never retried in a loop");
    assert!(started.elapsed() < Duration::from_secs(2), "no back-off waits");
    assert!(!is_final_failure(error), "never a failure with Retry");
    assert_eq!(after_attempt(&mut item, false, &result), AfterAttempt::Keep, "never removed: the audio stays");
    assert_eq!(item.state, states::STORAGE_FULL);
    assert!(!item.is_failed());
    assert_eq!((item.attempts, item.last_error.as_deref()), (0, None), "not a try, nothing to show as an error");
    let first = item.storage_full_at.clone().expect("the time it was first held");
    assert!(chrono::DateTime::parse_from_rfc3339(&first).is_ok());
    assert!(primary.exists());
    let row = UploadItem::from(&item);
    assert_eq!(row.storage_full_at.as_deref(), Some(first.as_str()));
    // Held again after a release: the days still count from the first time.
    item.state = states::QUEUED.into();
    after_attempt(&mut item, false, &result);
    assert_eq!(item.storage_full_at.as_deref(), Some(first.as_str()));
}

#[tokio::test]
async fn what_older_apps_are_sent_for_a_full_storage_holds_the_recording_too() {
    for body in [storage_full_body("limit_reached", Some("storage_bytes")), storage_full_body("storage_limit_reached", None)] {
        let dir = tempfile::tempdir().unwrap();
        let primary = write_file(dir.path(), "recording.flac", 2_000, 44);
        let mut flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_000)]);
        flow.session_reply = Some(Reply::json(403, body.clone()));
        let (server, _) = flow.start();
        let mut item = pending(dir.path(), primary);
        let result = upload(&api(&server), &item).await.map(|session_id| UploadOutcome::Ready { session_id });
        assert!(chunk_requests(&server, "primary").is_empty());
        assert_eq!(after_attempt(&mut item, false, &result), AfterAttempt::Keep);
        assert_eq!((item.state.as_str(), item.attempts, item.last_error.as_deref()), (states::STORAGE_FULL, 0, None), "{body}");
    }
    // Another plan limit is still a refusal for good.
    let mut item = PendingUpload::default();
    let minutes: Result<UploadOutcome, AppError> = Err(AppError::Server { status: 403, message: "Monthly limit".into(), code: Some("limit_reached".into()), retry_after_secs: None });
    after_attempt(&mut item, false, &minutes);
    assert_eq!((item.state.as_str(), item.attempts), (states::FAILED, 1));
}

#[test]
fn a_server_error_is_still_tried_again_as_before() {
    let mut item = PendingUpload::default();
    let busy: Result<UploadOutcome, AppError> = Err(AppError::Server { status: 500, message: "".into(), code: None, retry_after_secs: None });
    assert_eq!(after_attempt(&mut item, false, &busy), AfterAttempt::Keep);
    assert_eq!((item.state.as_str(), item.attempts, item.storage_full_at.as_deref()), (states::QUEUED, 1, None));
}

#[test]
fn held_recordings_are_not_sent_while_full_and_go_again_when_there_is_room() {
    let dir = tempfile::tempdir().unwrap();
    let item = |name: &str, len: usize, state: &str| {
        let folder = dir.path().join(name);
        std::fs::create_dir_all(&folder).unwrap();
        let primary = write_file(&folder, "recording.flac", len, 45);
        PendingUpload { state: state.into(), storage_full_at: (state == states::STORAGE_FULL).then(|| "2026-12-14T09:00:00+00:00".to_string()), ..pending(&folder, primary) }
    };
    let mut queue = UploadQueue { items: vec![item("old", 3_000, states::STORAGE_FULL), item("new", 1_000, states::QUEUED), item("big", 9_000, states::STORAGE_FULL)] };
    assert_eq!(queue.sendable(None), ["new"], "held ones wait");
    assert_eq!((queue.failed(), queue.active()), (0, 1), "held is neither failed nor on its way");
    let held = queue.held_storage();
    assert_eq!(held, [("old".to_string(), 3_000), ("big".to_string(), 9_000)], "oldest first, with their size here");

    // Full: none goes. Room for the first only: it goes, the big one waits. Unlimited: all go.
    assert!(desktop_lib::storage::to_resume(&held, &space("full", Some(1 << 31), Some(0))).is_empty());
    let room = desktop_lib::storage::to_resume(&held, &space("urgent", Some(1 << 31), Some(5_000)));
    assert_eq!(room, ["old"]);
    assert_eq!(queue.release_storage(&room), 1);
    assert_eq!(queue.sendable(None), ["old", "new"]);
    assert_eq!(queue.items[0].storage_full_at.as_deref(), Some("2026-12-14T09:00:00+00:00"), "the first time it was held is kept");
    assert_eq!(desktop_lib::storage::to_resume(&queue.held_storage(), &space("full", None, None)), ["big"]);
    assert_eq!(queue.release_storage(&["big".to_string()]), 1);
    assert!(queue.held_storage().is_empty());
    assert_eq!(queue.release_storage(&["new".to_string()]), 0, "only held ones are released");
}

#[tokio::test]
async fn with_the_safety_net_off_a_recording_refused_on_its_way_is_still_kept() {
    // A plan with 0 days: calls stop being recorded once the storage is full, but one already made and refused while it
    // uploads is kept here, never failed and never deleted, and no day ever asks about it.
    let dir = tempfile::tempdir().unwrap();
    let primary = write_file(dir.path(), "recording.flac", 2_500, 46);
    let mut body = storage_full_body("storage_full", Some("storage_bytes"));
    body["full_device_days"] = json!(0);
    let answer = body.clone();
    let flow = Flow::new(1_000, vec![Slot::fresh("primary", 2_500)]).inject(move |index, _| (index == 1).then(|| Reply::json(507, answer.clone())));
    let (server, _) = flow.start();
    let mut item = pending(dir.path(), primary.clone());
    let result = upload(&api(&server), &item).await.map(|session_id| UploadOutcome::Ready { session_id });
    assert!(result.as_ref().unwrap_err().is_storage_full());
    // (Read from the body here: other tests in this file are refused at the same time.)
    let refusal = desktop_lib::storage::refusal_from(&body);
    assert_eq!(refusal.and_then(|r| r.full_device_days), Some(0), "the refusal's days");
    item.storage_full_days = desktop_lib::storage::days_at_refusal(refusal.as_ref(), None);
    assert_eq!(after_attempt(&mut item, false, &result), AfterAttempt::Keep);
    assert_eq!((item.state.as_str(), item.storage_full_days), (states::STORAGE_FULL, Some(0)));
    assert!(!is_final_failure(result.as_ref().unwrap_err()));
    let mut items = vec![item];
    let later = chrono::Utc::now() + chrono::Duration::days(60);
    assert!(desktop_lib::storage::held_notices(&mut items, Some(7), later).is_empty(), "its own 0 days: nothing to tell");
    assert_eq!(items[0].state, states::STORAGE_FULL);
    assert!(primary.exists(), "the audio stays");
    assert_eq!(UploadItem::from(&items[0]).storage_full_days, Some(0));
}
