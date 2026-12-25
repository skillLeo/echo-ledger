//! Every JSON example of the README is a real input or a real job.

use madad_record::{Input, Job};

#[test]
fn every_example_can_be_read_and_comes_back_the_same() {
    let readme = include_str!("../README.md");
    let mut seen = 0;
    for block in readme.split("```json\n").skip(1) {
        let text = block.split("\n```").next().unwrap();
        let value: serde_json::Value = serde_json::from_str(text).expect("the example is JSON");
        let back = match (value.get("in"), value.get("do")) {
            (Some(_), None) => serde_json::to_value(serde_json::from_str::<Input>(text).map_err(|e| format!("{e}: {text}")).unwrap()),
            (None, Some(_)) => serde_json::to_value(serde_json::from_str::<Job>(text).map_err(|e| format!("{e}: {text}")).unwrap()),
            _ => panic!("an example is an input or a job: {text}"),
        };
        assert_eq!(back.unwrap(), value, "nothing is lost on the way");
        seen += 1;
    }
    assert_eq!(seen, 14);
}
