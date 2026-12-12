import {createRequire} from 'node:module';
import assert from 'node:assert/strict';
import {test} from 'node:test';
const require=createRequire(import.meta.url),{assertImageTemplate}=require('../isolated/project-template-contract.cjs');
for(const tier of ['framework','plugin','parent','child'])test('exact '+tier+' owner required',()=>{
 const expected='/fixture/'+tier+'/src/templates/blocks/image/image.twig';assertImageTemplate(expected,expected);
 assert.throws(()=>assertImageTemplate('/fixture/wrong/src/templates/blocks/image/image.twig',expected));
 assert.throws(()=>assertImageTemplate(undefined,expected));
});
test('missing intended owner never passes',()=>{for(const value of [null,undefined,'',42])assert.throws(()=>assertImageTemplate(value,value));});
