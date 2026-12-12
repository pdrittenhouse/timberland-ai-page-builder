"""Validated, inspectable build commands for both component-plugin and framework-only image projects."""
import json, re

def development_plan(project):
    for slug in (project.parent, project.child):
        if not isinstance(slug, str) or not re.fullmatch(r'[a-z0-9][a-z0-9-]{0,62}', slug):
            raise ValueError('Invalid project theme slug')
    child = '/build/project/wp-content/themes/' + project.child
    parent = '/build/project/wp-content/themes/' + project.parent
    framework = '/build/framework'
    acf = ['--acf', framework + '/src/acf-json']
    plugin = project.image_block_plugin
    if plugin is not None:
        if not isinstance(plugin, str) or not re.fullmatch(r'[a-z0-9][a-z0-9-]{0,62}', plugin) or plugin not in project.plugins:
            raise ValueError('Image component plugin is not declared')
        acf += ['--acf', '/build/project/wp-content/plugins/' + plugin + '/src/acf-json']
    acf += ['--acf', parent + '/src/acf-json']
    return [
        ['fixture-pattern-schema', 'node', [framework+'/src/tools/gen-pattern-schemas.mjs','--root',child], child],
        ['fixture-block-schema', 'node', [framework+'/src/tools/gen-block-schemas.mjs','--root',child] + acf, child],
        ['fixture-parent-build', 'npm', ['run','build:prod'], parent],
        ['fixture-prod-build', 'npm', ['run','build:prod'], child],
    ]

def driver_source(project):
    return "const commands=" + json.dumps(development_plan(project)) + ";\n" + r"""
const {spawnSync}=require('node:child_process'), fs=require('fs');
const scan=JSON.parse(fs.readFileSync(process.env.TIMBERLAND_ICON_SCAN,'utf8'));
for (const target of new Set(commands.map(row=>row[3]))) {
  fs.mkdirSync(target+'/tests/icons',{recursive:true});
  fs.writeFileSync(target+'/tests/icons/stored-values.json',JSON.stringify(scan)+'\n');
}
fs.mkdirSync('/build/build-logs',{recursive:true});
for (const [label,bin,args,cwd] of commands) {
  const t0=Date.now(),r=spawnSync(bin,args,{cwd,env:process.env,encoding:'utf8',maxBuffer:32*1024*1024});
  fs.writeFileSync('/build/build-logs/'+label+'.log',(r.stdout||'')+(r.stderr||''));
  console.log(label,r.status,(Date.now()-t0)+'ms');
  if(r.status!==0){console.error((r.stdout||'')+(r.stderr||''));process.exit(r.status||1)}
}
"""
