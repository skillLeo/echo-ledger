//! What the second hearing of a call needs of this app (`madad::call::Here`).

use std::path::PathBuf;
use std::sync::Arc;

use chrono::{DateTime, Utc};
use futures_util::future::BoxFuture;
use serde::Deserialize;
use tauri::{AppHandle, Manager};

use super::sender::NoTicket;
use crate::AppState;
use crate::assist::client::RelayGrant;
use crate::audio::RecordingMode;
use crate::audio::recorder::CheckSink;
use crate::audio::types::Channel;
use crate::error::{AppError, AppResult};
use crate::madad::call::Here;
use crate::my_account::AccountReply;
use crate::net::api::ApiClient;

pub struct App(pub AppHandle);

impl Here for App {
    fn recording(&self) -> Option<Arc<str>> {
        let info = self.0.state::<AppState>().capture.info()?;
        (info.mode == RecordingMode::Call).then(|| info.client_ref.into())
    }

    fn session(&self, recording: &str) -> Option<String> {
        self.0.state::<AppState>().session_link.lock().unwrap_or_else(|p| p.into_inner()).session_for(recording)
    }

    fn ticket(&self, session: String) -> BoxFuture<'static, Result<RelayGrant, NoTicket>> {
        let state = self.0.state::<AppState>();
        let pins = crate::assist::relay_pins(state.server_config.lock().unwrap_or_else(|p| p.into_inner()).as_ref());
        let api = state.api();
        Box::pin(async move { ticket(&api.map_err(|_| NoTicket::Later)?, &session, pins).await })
    }

    fn listen(&self, recording: &str, side: Channel, sink: Option<CheckSink>) {
        self.0.state::<AppState>().capture.set_check_sink(recording, side, sink);
    }

    fn translate(&self, _recording: Option<&str>) {}

    fn folder(&self, recording: &str) -> Option<PathBuf> {
        Some(self.0.state::<AppState>().data_dir.join("recordings").join(recording))
    }

    fn hears_older(&self, can: bool) {
        crate::madad::hears_older(&self.0, can);
    }
}

/// `POST /api/madad/calls/{session}/ticket` (docs/MADAD_API.md): the ticket with which this call goes to the relay.
pub async fn ticket(api: &ApiClient, session: &str, pins: Vec<String>) -> Result<RelayGrant, NoTicket> {
    let answer = api.account_request("POST", &format!("madad/calls/{session}/ticket"), &serde_json::json!({})).await;
    read(answer, pins)
}

/// What the server's answer means (pure). A no of the server is one for this call: the person, the plan, the money, or a
/// recording that is over. Everything else can be better in a moment.
fn read(answer: AppResult<AccountReply>, pins: Vec<String>) -> Result<RelayGrant, NoTicket> {
    #[derive(Deserialize)]
    struct Ticket {
        url: String,
        token: String,
        expires_at: DateTime<Utc>,
    }
    match answer {
        Ok(reply) if reply.ok => {
            let Ticket { url, token, expires_at } = serde_json::from_value(reply.data).map_err(|_| NoTicket::Later)?;
            Ok(RelayGrant { url, token, expires_at, pins })
        }
        Ok(reply) if matches!(reply.status, 402 | 403 | 404 | 409 | 422) => Err(NoTicket::Never),
        // Signed out in the middle of the call.
        Err(AppError::NotPaired) => Err(NoTicket::Never),
        _ => Err(NoTicket::Later),
    }
}
