# Takes the tray row's code word for word out of the app's package_check.rs, so the program runs what the check runs.
import re, sys

text = open(sys.argv[1], encoding='utf-8').read()
wanted = [r'pub const TRAY_WAIT', r'const TRAY_NUMBERS', r'pub const NO_TRAY_HOST', r'pub enum TrayPlace', r'fn unless_empty', r'pub fn tray_placed', r'pub fn tray_unplaced',
          r'fn tray_row', r'fn arrow_of', r'fn taskbar_in_session\(\) -> Option<bool> \{\n    use windows']
out = ['// Taken word for word out of desktop/src-tauri/src/package_check.rs by take.py.']
for item in wanted:
    found = re.search(r'(?:^(?:///|#\[).*\n)*^' + item, text, re.M)
    if not found:
        sys.exit(f'not in {sys.argv[1]}: {item}')
    end = text.index(';\n' if 'const' in item else '\n}\n', found.end()) + (1 if 'const' in item else 2)
    out.append(text[found.start():end])
open(sys.argv[2], 'w', encoding='utf-8', newline='\n').write('\n\n'.join(out) + '\n')
print(f'{len(wanted)} items taken')
