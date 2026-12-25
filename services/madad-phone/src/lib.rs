//! The phone's way into the crates of a call. The rules stand in madad-record, the packing of the sound in madad-sound;
//! here is only what Kotlin needs to reach them (README.md).

pub mod call;
pub mod ear;
pub mod fault;
#[cfg(feature = "trial")]
mod heard;
mod java;
mod sound;
mod way;
