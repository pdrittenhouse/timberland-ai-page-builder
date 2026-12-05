"""Strict record parser. A diagnostic inside/after an informational array is still an error."""
import re
prefix=re.compile(r'^\[\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2} UTC\] (.*)$')
single=[
 re.compile(r'\[Timberland\] Block spans tiers: [a-z0-9-]+ \((?:framework|plugin|parent|child)(?: \+ (?:framework|plugin|parent|child))+\)'),
 re.compile(r'CHILD CACHE INVALIDATION - Post ID: [0-9]+ \| Post Type: [a-z0-9_-]+'),
 re.compile(r'CHILD CACHE INVALIDATION - Cleared hybrid cache for post: [0-9]+'),
 re.compile(r'Bootstrap Loader - Checking all templates in manifest'),
]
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
 errors=[];info=[]
 for record in records:
  if len(record)==1 and any(p.fullmatch(record[0]) for p in single):info.append(record);continue
  if (array_header.fullmatch(record[0]) and 3<=len(record)<=1004 and record[1]=='(' and record[-1]==')'
    and all(array_item.fullmatch(line) for line in record[2:-1])):info.append(record);continue
  errors.append('\n'.join(record))
 return {'informational':len(info),'unexpected':errors}
if __name__=='__main__':
 good='[03-Dec-2026 19:10:00 UTC] Bootstrap Loader - Detected components: Array\n(\n    [0] => images\n)\n'
 assert not audit(good)['unexpected']
 for bad in [good+'PHP Warning: hidden\n', good+'[03-Dec-2026 19:10:01 UTC] PHP Notice: test\n',good.replace('[0] => images','[0] => images PHP Warning: test')]:assert audit(bad)['unexpected']
 print('PASS: actual log parser accepts known records and rejects three diagnostic corruption controls')
