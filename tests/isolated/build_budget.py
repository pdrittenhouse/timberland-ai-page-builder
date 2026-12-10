"""The one shared end-to-end budget for contained development builds, and a supervised way to run the builder under it (Python callers)."""
import json, os, pathlib, re, signal, subprocess, time, types

_FILE = pathlib.Path(__file__).resolve().parent / 'build-budget.json'


def load() -> dict:
    data = json.loads(_FILE.read_text())
    for key in ('end_to_end_seconds', 'outer_slack_seconds', 'interrupt_grace_seconds'):
        if not isinstance(data.get(key), int) or data[key] <= 0:
            raise SystemExit('build-budget.json: ' + key + ' must be a positive integer')
    return data


def outer_seconds() -> int:
    b = load()
    return b['end_to_end_seconds'] + b['outer_slack_seconds']


def supervised(argv, *, env=None, cwd=None):
    """Run the builder and wait at most the outer budget. On expiry SIGTERM the WRAPPER (it removes its own labelled containers/networks and writes its timing file), wait
    the grace period, then SIGKILL. Returns (returncode, stdout, stderr, outer_timeout_hit). Output is never discarded: partial output of a timed-out run is returned."""
    b = load()
    proc = subprocess.Popen(argv, env=env, cwd=cwd, text=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE, start_new_session=True)
    hit = False
    try:
        out, err = proc.communicate(timeout=outer_seconds())
    except subprocess.TimeoutExpired:
        hit = True
        proc.send_signal(signal.SIGTERM)
        try:
            out, err = proc.communicate(timeout=b['interrupt_grace_seconds'])
        except subprocess.TimeoutExpired:
            os.killpg(proc.pid, signal.SIGKILL)
            out, err = proc.communicate()
    except BaseException:
        proc.send_signal(signal.SIGTERM)
        try:
            proc.communicate(timeout=b['interrupt_grace_seconds'])
        except subprocess.TimeoutExpired:
            os.killpg(proc.pid, signal.SIGKILL)
            proc.communicate()
        raise
    return proc.returncode, out or '', err or '', hit


def adopt_owner_token(module):
    """Make the isolated-build module use the ownership token a supervisor generated for THIS invocation (env TAIPB_BUILD_OWNER_TOKEN, 24 lowercase hex characters),
    so that a supervisor that had to SIGKILL the wrapper can find and remove exactly the labelled resources of this invocation and nothing else. Without the variable the
    module keeps generating its own token. Only the 12-byte request (the control token) is answered with the supplied value; every other secrets call is untouched."""
    token = os.environ.get('TAIPB_BUILD_OWNER_TOKEN')
    if not token:
        return None
    if not re.fullmatch(r'[0-9a-f]{24}', token):
        raise SystemExit('TAIPB_BUILD_OWNER_TOKEN must be 24 lowercase hex characters')
    real = module.secrets.token_hex
    module.secrets = types.SimpleNamespace(token_hex=lambda n=None: token if n == 12 else real(n))
    return token
