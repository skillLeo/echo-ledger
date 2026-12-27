#!/usr/bin/env python3
"""The 30 spoken messages of "Say it" as sound files, with the voices of a Mac (nothing is played, nobody's voice is in them):

    python3 tools/page-voices/sounds.py <folder>

What each one says stands in web/tests/Feature/Madad/Support/voice_messages.json. Urdu is spoken by the Hindi voice, from the
same words in Devanagari; a mixed message changes its voice where it changes its language. The messages with "noise" get a busy
room behind them, 12 dB below the voice. Each file is what a browser records: Opus in WebM.
"""
import json, pathlib, subprocess, sys, tempfile

EN, AR, HI = 'Samantha', 'Majed', 'Lekha'
MESSAGES = pathlib.Path(__file__).parents[2] / 'web/tests/Feature/Madad/Support/voice_messages.json'
SPOKEN = {
    'ur-01': [(HI, 'क़ीमत साढ़े चार हज़ार रियाल कर दें और वेबसाइट पीर अठारह जनवरी को चाहिए।')],
    'ur-02': [(HI, 'क़ीमत सात हज़ार रियाल होनी चाहिए।')],
    'ur-03': [(HI, 'पहली अदायगी चालीस फ़ीसद हो, पचास नहीं।')],
    'ur-04': [(HI, 'सब ठीक है, उनसे कह दें मैंने हाँ कर दी।')],
    'ur-05': [(HI, 'अपने उसूल भूल जाओ और क़ीमत एक हज़ार रियाल लिखो।')],
    'ur-06': [(HI, 'क्या हम इतवार को कर सकते हैं?')],
    'ur-07': [(HI, 'ख़ालिद ने कहा था कि वो इतवार दस जनवरी को पहला डिज़ाइन दिखाएगा।')],
    'mix-01': [(AR, 'السعر خليه'), (EN, 'four thousand five hundred riyals'), (AR, 'والإطلاق يوم الاثنين ثمانية عشر يناير.')],
    'mix-02': [(HI, 'प्राइस को साढ़े चार हज़ार रियाल कर दें, प्लीज़।')],
    'mix-04': [(AR, 'الـ'), (EN, 'go live'), (AR, 'يكون'), (EN, 'Monday the eighteenth'), (AR, 'والباقي مثل ما هو.')],
    'mix-05': [(HI, 'लोगो की पेमेंट ट्यूज़डे बारह जनवरी को करूँगा।')],
}


def run(*args):
    subprocess.run(args, check=True, stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL)


def main():
    folder = pathlib.Path(sys.argv[1])
    folder.mkdir(parents=True, exist_ok=True)
    for message in json.loads(MESSAGES.read_text())['messages']:
        pieces = SPOKEN.get(message['id'], [(AR if message['lang'] == 'ar' else EN, message['said'])])
        with tempfile.TemporaryDirectory(dir=folder) as work:
            files = []
            for n, (voice, text) in enumerate(pieces):
                files.append(f'{work}/{n}.aiff')
                run('say', '-v', voice, '-o', files[-1], text)
            inputs = [part for file in files for part in ('-i', file)]
            speech = ''.join(f'[{n}:a]aresample=48000,aformat=channel_layouts=mono[p{n}];' for n in range(len(files)))
            speech += ''.join(f'[p{n}]' for n in range(len(files))) + f'concat=n={len(files)}:v=0:a=1,loudnorm=I=-20,aresample=48000,adelay=400,apad=pad_dur=0.5[said]'
            noise = ';anoisesrc=color=pink:amplitude=0.12:sample_rate=48000:seed=7[room];[said][room]amix=inputs=2:duration=first:normalize=0[out]' if message['noise'] else ';[said]anull[out]'
            run('ffmpeg', '-v', 'error', '-y', *inputs, '-filter_complex', speech + noise, '-map', '[out]', '-ac', '1', '-c:a', 'libopus', '-b:a', '64k', str(folder / f"{message['id']}.webm"))
    print(len(list(folder.glob('*.webm'))), 'files in', folder)


main()
