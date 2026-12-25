"""One large speech model at a time on this computer:   python3 one_model.py <command ...>
Waits for its turn, then becomes the command. The turn ends when the command ends, however it ends. Large models hold 3 to 9 GB each;
two of them together push everybody else's work out of memory."""
import fcntl
import os
import sys
import time

path = os.path.join(os.path.expanduser(os.environ.get("MADAD_BENCH_WORK", "~/madad-bench")), ".one-model.lock")
fd = os.open(path, os.O_RDWR | os.O_CREAT, 0o600)
os.set_inheritable(fd, True)
said = 0.0
while True:
    try:
        fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        break
    except BlockingIOError:
        if time.time() - said > 60:
            said = time.time()
            print("waiting for another speech model to finish", file=sys.stderr, flush=True)
        time.sleep(2)
os.execvp(sys.argv[1], sys.argv[1:])
