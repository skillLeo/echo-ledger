#!/usr/bin/env bash
# threads-when-quiet.sh <log> <folder> <results> [seconds]: beside a run of the unit tests. When neither <log> (what Gradle
# prints) nor <results> (what the tests write) has grown for so many seconds (300), it writes what every thread of every
# test process does, into this output and into <folder>, and again after each further such time, six times at most. It
# changes nothing in the run: a part that is only slow goes on, one that stands still says where before its time is over.
# It ends with the run: the caller stops it. JAVA_HOME names the JDK the tests run on.
set -u
log=$1 folder=$2 results=$3 every=${4:-300}
step=$((every < 30 ? every : 30))
jdk="$JAVA_HOME/bin"

size() {
  { cat "$log" 2> /dev/null | wc -c; find "$results" -type f -exec cat {} + 2> /dev/null | wc -c; } | tr -d ' \n'
}

threads() {
  local pid=$1
  echo "== test process $pid"
  timeout 30 "$jdk/jcmd" "$pid" GC.heap_info 2>&1
  timeout 60 "$jdk/jcmd" "$pid" Thread.print -l 2>&1 && return
  # It does not answer: one of its threads never comes to a place where it can stop. Read it from outside.
  echo "== $pid does not answer, read from outside"
  if command -v sudo > /dev/null && sudo -n true 2> /dev/null; then
    sudo timeout 120 "$jdk/jhsdb" jstack --pid "$pid" 2>&1
  else
    timeout 120 "$jdk/jhsdb" jstack --pid "$pid" 2>&1
  fi
}

# Stopped by the caller, it leaves no sleep behind that would hold the step's output open.
trap 'kill "$nap" 2> /dev/null; exit 0' TERM INT
nap='' last=$(size) quiet=0 told=0
while [ "$told" -lt 6 ]; do
  sleep "$step" &
  nap=$!
  wait "$nap"
  now=$(size)
  if [ "$now" != "$last" ]; then
    last=$now quiet=0
    continue
  fi
  quiet=$((quiet + step))
  [ "$quiet" -ge "$every" ] || continue
  quiet=0 told=$((told + 1))
  mkdir -p "$folder"
  {
    echo "== $(date -u +%H:%M:%S) UTC: nothing for $every s, time $told"
    pids=$("$jdk/jps" -l | awk '/GradleWorkerMain/ { print $1 }')
    [ -n "$pids" ] || echo "== no test process runs"
    for pid in $pids; do threads "$pid"; done
  } | tee "$folder/threads-$told.txt"
done
