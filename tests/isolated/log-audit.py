"""Strict record parser. A diagnostic inside/after an informational array is still an error."""
import re
prefix=re.compile(r'^\[\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2} UTC\] (.*)$')
single=[
 re.compile(r'\[Timberland\] Block spans tiers: [a-z0-9-]+ \((?:framework|plugin|parent|child)(?: \+ (?:framework|plugin|parent|child))+\)'),
 re.compile(r'CHILD CACHE INVALIDATION - Post ID: [0-9]+ \| Post Type: [a-z0-9_-]+'),
 re.compile(r'CHILD CACHE INVALIDATION - Cleared hybrid cache for post: [0-9]+'),
 re.compile(r'Bootstrap Loader - Checking all templates in manifest'),
]
# The native handoff chain INJECTS two SQL faults on purpose (handoff-chain-fixture.php rewrites a COMMIT / a post UPDATE into these exact invalid statements). WordPress logs the resulting
# database error; those exact, fully-formed records are counted separately so the run can prove the faults really fired. Any other database error is still unexpected.
injected=re.compile(r"WordPress database error You have an error in your SQL syntax; check the manual that corresponds to your MySQL server version for the right syntax to use near '(?:COMMIT|UPDATE)_FAULT_INJECTED_BY_FIXTURE' at line 1 for query (?:COMMIT|UPDATE)_FAULT_INJECTED_BY_FIXTURE made by [A-Za-z0-9_.\\(){}>:', \-\[\]]+")
array_header=re.compile(r'Bootstrap Loader - (?:Template components|Detected components|Patterns|Components): Array')
array_item=re.compile(r'\s+\[[0-9]+\] => [a-zA-Z0-9_./-]+')
def audit(text):
 records=[]
 for raw in text.splitlines():
  match=prefix.fullmatch(raw)
  if match:records.append([match.group(1)])
  elif raw.strip():
   if not records:records.append([raw])
   else:records[-1].append(raw)
 errors=[];info=[];faults=[]
 for record in records:
  if len(record)==1 and any(p.fullmatch(record[0]) for p in single):info.append(record);continue
  if len(record)==1 and injected.fullmatch(record[0]):faults.append(record);continue
  if (array_header.fullmatch(record[0]) and 3<=len(record)<=1004 and record[1]=='(' and record[-1]==')'
    and all(array_item.fullmatch(line) for line in record[2:-1])):info.append(record);continue
  errors.append('\n'.join(record))
 return {'informational':len(info),'injected_faults':len(faults),'unexpected':errors}
if __name__=='__main__':
 good='[03-Dec-2026 19:10:00 UTC] Bootstrap Loader - Detected components: Array\n(\n    [0] => images\n)\n'
 assert not audit(good)['unexpected']
 for bad in [good+'PHP Warning: hidden\n', good+'[03-Dec-2026 19:10:01 UTC] PHP Notice: test\n',good.replace('[0] => images','[0] => images PHP Warning: test')]:assert audit(bad)['unexpected']
 fault='[03-Dec-2026 19:10:02 UTC] WordPress database error You have an error in your SQL syntax; check the manual that corresponds to your MySQL server version for the right syntax to use near \'COMMIT_FAULT_INJECTED_BY_FIXTURE\' at line 1 for query COMMIT_FAULT_INJECTED_BY_FIXTURE made by require(\'wp-blog-header.php\'), wp, ProjectEditing::transaction\n'
 assert audit(good+fault)['injected_faults']==1 and not audit(good+fault)['unexpected']
 for bad in [fault.replace('COMMIT_FAULT_INJECTED_BY_FIXTURE','COMMIT_FAULT'),fault+'#trailing diagnostic',fault.replace('near','near x')]:assert audit(bad)['unexpected'],bad
 print('PASS: actual log parser accepts known records and rejects three diagnostic corruption controls; counts only the exact injected-fault records and rejects three altered copies of one')
