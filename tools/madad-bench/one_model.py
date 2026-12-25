"""One large speech model at a time on this computer:   python3 one_model.py <command ...>
Waits for its turn, then becomes the command. The turn ends when the command ends, however it ends. Large models hold 3 to 9 GB each;
two of them together push everybody else's work out of memory. An ear takes its turn by itself (ears.py), and only when it has to hear something
new; under this command it has the turn already."""
import fcntl
import os
import sys
import time

HAS_IT = "MADAD_HAS_THE_TURN"


def take(folder: str) -> int:
    """Waits, and gives the open file. The turn lasts as long as it is open."""
    fd = os.open(os.path.join(folder, ".one-model.lock"), os.O_RDWR | os.O_CREAT, 0o600)
    said = 0.0
    while True:
        try:
            fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
            return fd
        except BlockingIOError:
            if time.time() - said > 60:
                said = time.time()
                print("waiting for another speech model to finish", file=sys.stderr, flush=True)
            time.sleep(2)


if __name__ == "__main__":
    if not os.environ.get(HAS_IT):
        os.set_inheritable(take(os.path.expanduser(os.environ.get("MADAD_BENCH_WORK", "~/madad-bench"))), True)
        os.environ[HAS_IT] = "1"
    os.execvp(sys.argv[1], sys.argv[1:])
