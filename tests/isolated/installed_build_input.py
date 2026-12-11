"""Verified physical framework input for disposable generated-child build tests."""
import contextlib, hashlib, json, os, pathlib, shutil, tempfile

def inventory(root):
    root=pathlib.Path(root);files={}
    for folder,dirs,names in os.walk(root,followlinks=False):
        dirs[:]=[name for name in dirs if name not in ['.git','node_modules']]
        for name in dirs+names:
            path=pathlib.Path(folder)/name
            if path.is_symlink():raise RuntimeError('Framework build input must be physical')
        for name in names:
            path=pathlib.Path(folder)/name
            if not path.is_file():raise RuntimeError('Unsupported framework input')
            files[path.relative_to(root).as_posix()]={'sha256':hashlib.sha256(path.read_bytes()).hexdigest(),'mode':path.stat().st_mode&0o777}
    if not files:raise RuntimeError('Empty framework build input')
    return files

INPUT_ROLES=('installed-package','runtime-projection','source-checkout')

@contextlib.contextmanager
def prepared_framework(source,parent,dependency_cache,role,*,vendor_path):
    # role is the input role the caller actually selected; it is never defaulted so it cannot be assumed.
    if role not in INPUT_ROLES:raise RuntimeError('Unknown framework input role: '+repr(role))
    source=pathlib.Path(source);parent=pathlib.Path(parent);dependency_cache=pathlib.Path(dependency_cache).resolve(strict=True)
    temp=pathlib.Path(tempfile.gettempdir()).resolve()
    if source.is_symlink()or not source.resolve().is_relative_to(temp)or not parent.resolve().is_relative_to(temp)or not dependency_cache.is_relative_to(temp):raise RuntimeError('Private physical framework and private build caches required')
    # vendor_path comes from the project descriptor (vendor/<vendor>/<package>); it is never defaulted.
    link=parent/vendor_path
    if not link.is_symlink():raise RuntimeError('Disposable parent requires its explicit framework link')
    original=os.readlink(link);expected=inventory(source)
    with tempfile.TemporaryDirectory(prefix='taipb-installed-build-input-')as directory:
        staged=pathlib.Path(directory).resolve()/'framework'
        shutil.copytree(source,staged,ignore=shutil.ignore_patterns('.git','node_modules'),symlinks=True)
        observed=inventory(staged)
        if observed!=expected:raise RuntimeError('Installed framework build input bytes/modes changed')
        tree=hashlib.sha256(json.dumps(expected,sort_keys=True,separators=(',',':')).encode()).hexdigest()
        # Development dependencies are a distinct declared read-only container mount.
        (staged/'node_modules').symlink_to(dependency_cache,target_is_directory=True)
        link.unlink();link.symlink_to(staged,target_is_directory=True)
        try:
            yield staged,{'selected_framework':str(source.resolve()),'files':len(expected),'source_tree_sha256':tree,'staged_tree_sha256':tree,'exact_sets_bytes_modes':True,'copied_from_selected_framework':True,'input_role':role,'source_checkout_used_for_code':role=='source-checkout','development_cache_separate':True}
        finally:
            link.unlink();link.symlink_to(original,target_is_directory=True)
