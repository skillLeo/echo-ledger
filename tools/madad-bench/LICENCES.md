# Voices and noise used by the bench

Every voice and noise source was checked before use. We are a commercial company, so only sources that allow commercial use are used.
Read the source again before adding a voice; add it here with its licence.

| Source | Used for | Licence | Use |
|---|---|---|---|
| eSpeak NG 1.52 (program, GPL-3.0) | Urdu, English computer voices (its Arabic drops the short vowels and is not used) | the program is GPL; the speech it makes is ours to use | yes |
| Piper voice `en_GB-cori-medium` | English | data: Hi-Fi Multi-Speaker English TTS (NVIDIA, OpenSLR 109), CC BY 4.0 | yes |
| Piper voice `en_GB-northern_english_male-medium` | English | data: OpenSLR 83, CC BY-SA 4.0 | yes |
| Supertonic 3 (Supertone), the ten built-in voices M1 to M5 and F1 to F5 | Arabic, English, and Urdu written in Devanagari through its Hindi | weights BigScience Open RAIL-M, whose use restrictions our test sound keeps (it asks to say that the sound is machine-made: every table does); code MIT | yes |
| Urdu Matcha-TTS (`AhsanTalal/urdu-matcha-tts`, revision d2201d25) with the vocoder `BSC-LT/vocos-mel-22khz` (revision b4b331d8) | Urdu | both Apache-2.0; training data UrduSpeech, built from AI4Bharat Rasa, both CC BY 4.0 (credit when shared) | yes |
| Chatterbox Multilingual V3 (Resemble AI, code commit ab55923c, weights revision 5bb1f6ee), built-in default voice only | Arabic, English | code and weights MIT; every clip keeps the inaudible Perth watermark | yes |
| DEMAND noise, STRAFFIC and OOFFICE, channel 1 (zenodo.org/records/1227121) | street and office noise | CC BY 4.0 (credit when shared) | yes |
| macOS system voices (`say`) | — | the macOS licence allows them only "for your personal, non-commercial use" | no |
| Piper `ar_JO-kareem` | — | its training data states no licence | no |
| Piper `en_US-lessac`, `en_US-ryan`, `en_US-hfc_*` | — | non-commercial data licences | no |
| Piper `en_GB-alan` | — | data "all rights reserved" | no |
| Meta MMS-TTS, Coqui XTTS-v2 | — | non-commercial licences | no |
| Mixat, Casablanca (speech sets) | — | non-commercial only | no |

## Ears run on this computer

| Model | Licence | Use |
|---|---|---|
| Whisper large-v3, MLX conversion `mlx-community/whisper-large-v3-mlx` (revision 49e6aa28) | MIT | yes; the same model as the after-call engine for Urdu and English, run here with greedy decoding |
| Omnilingual ASR, `omniASR_CTC_1B_v2` (Meta), conversion `hf-audio/omniasr-ctc-1b-v2` (revision 9e5b822c) | Apache-2.0, code and weights | yes, as the second ear: another family than Whisper, so the two make different mistakes. Never as proof for the product, which uses cloud engines |
