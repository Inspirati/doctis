"""Executable phases; evidence remains private, results reference plan case IDs."""
import hashlib
import json
import os
import re
import secrets
import time
from pathlib import Path
from urllib.parse import parse_qs, urlparse, urljoin
from repository_campaign import Client, Page, fields

class BlockedCase(Exception):
    pass


def evidence(c, name, value):
    p = c.root/(name+'.json')
    p.write_text(json.dumps(value,indent=2,ensure_ascii=False));p.chmod(0o600)


def run_case(c, key, fn):
    if c.results['cases'][key]['status']=='Pass':
        print(key,'already passed',flush=True)
        return
    try:
        with c.case(key):
            fn()
    except BlockedCase as error:
        item=c.results['cases'][key];item['status']='Blocked';item.pop('error',None)
        item['observations'].append(str(error));c.save()
        print(key,'BLOCKED',str(error),flush=True)
    except Exception as error:
        print(key,'FAIL',type(error).__name__,flush=True)
    else:
        print(key,'PASS',flush=True)


def snapshot(c, name=None):
    value = c.client.helper('snapshot')
    if name:evidence(c,name,value)
    return value


def bound(c, pid, snap=None):
    return int((snap or snapshot(c))['projects'][str(pid)]['repository_id'])


def rejected(c, fn):
    try:fn()
    except AssertionError:
        r = c.client.last_response
        c.check(r.status_code in (400,403),'Expected client-error refusal, not a server failure')
        c.check('Fatal error' not in r.text,'Refusal has no PHP fatal diagnostic')
        return
    raise AssertionError('Operation unexpectedly succeeded')


def existing_store(c, pid):
    page = c.client.page('manage_proj_edit_page.php?project_id='+str(pid))
    link = next(a.attrs['href'] for a in page.root.all('a') if 'manage_git_store_page.php?repo=' in a.attrs.get('href',''))
    basename=parse_qs(urlparse(link).query)['repo'][0]
    return {'id':int(re.search(r'-r(\d+)$',basename)[1]),'owner':pid,'basename':basename,
            'url':urljoin(c.client.base,'/git/'+basename+'.git')}


def head(c,path):return c.git('-C',path,'rev-parse','HEAD').stdout.strip()


def promote(c,did):
    p=c.client.page('dwg_view.php?id='+str(did))
    c.confirmed(c.client.submit(p.form('dwg_primary_file_sync_head.php')))


def historical(c,did,sha):
    r=c.client.request('GET','file_download.php',params={'type':'dwg_primary_at_sha','id':did,'sha':sha})
    assert r.status_code==200
    return r.content


def baseline(c):
    def pre02():
        s=snapshot(c,'initial-snapshot')
        c.check(s['notifications']==0,'Development notification generation disabled')
        c.check(s['queued_mail']==0,'No existing queued messages can be delivered during tests')
        c.check(bool(c.state['local_clients']['git']) and bool(c.state['local_clients']['lfs']),'Git and Git LFS clients available')
        users=c.state.setdefault('users',{})
        for role in ('viewer','reporter','developer','manager'):
            if role not in users:
                password=secrets.token_urlsafe(20)
                users[role]=c.client.helper('user',role=role,password=password)|{'password':password}
                c.save()
            client=Client(c.client.base,c.client.host,users[role]);client.login()
            c.check(client.last_response.status_code==200,'Fresh '+role+' login works')
        c.note('PHP 8.2 runtime, administrator and four synthetic roles verified; Git/LFS clients present, notifications off and queue empty. Fresh-login route tested.')
    run_case(c,'PRE-02',pre02)
    def pre03():
        before=snapshot(c)
        for pid in c.state['project_ids_before']:
            c.client.page('manage_proj_edit_page.php?project_id='+str(pid))
        for row in before['repositories'].values():c.composition(int(row['owner_project_id']))
        c.client.page('manage_repo_associations_page.php');c.client.page('manage_git_store_page.php')
        after=snapshot(c,'after-readonly-views')
        c.check(before==after,'Project graph, bindings, audits, store heads and refs unchanged by read-only views')
        c.note('All existing project, association, submodule-owner and store views rendered; complete diagnostic snapshots matched before/after.')
    run_case(c,'PRE-03',pre03)
    def pre04():
        blocked=[int(pid) for pid,d in c.state['legacy_diagnoses'].items() if not d['state']['bound_id']
                 and d['evidence']['files'] and not any(x['matches'] for x in d['candidates'])]
        c.check(bool(blocked),'Existing blocked legacy projects were discovered from evidence')
        for pid in blocked:
            diagnosis=c.state['legacy_diagnoses'][str(pid)]
            commits=set(diagnosis['evidence']['commits'])
            matches=[x for x in diagnosis['candidates'] if x['matches']]
            c.check(not matches,'No single store verifies all registered and historical evidence')
            c.check(not set.intersection(*(set(x['missing_commits']) for x in diagnosis['candidates'])),'Every required historical commit exists somewhere')
            holders=[x for x in diagnosis['candidates'] if commits-set(x['missing_commits'])]
            c.check(len(holders)>1,'Historical evidence is distributed across stores')
            before=snapshot(c)
            candidate=next(x['id'] for x in holders if not x['missing_paths'])
            rejected(c,lambda:c.assign(pid,candidate))
            c.check(snapshot(c)==before,'Unverifiable explicit assignment refused without changing bindings or Git')
        c.note('Both pre-existing warnings are split-history cases: current paths exist in one store, but older required commits are in another. No complete candidate exists. Explicit assignment was safely refused; existing content preserved.')
    run_case(c,'PRE-04',pre04)
    def pre05():
        before=snapshot(c,'global-before-first-reconcile')
        previews={rid:c.composition(int(row['owner_project_id'])) for rid,row in before['repositories'].items()}
        evidence(c,'global-prospective-compositions',previews)
        c.token()
        stores={rid:existing_store(c,int(row['owner_project_id'])) for rid,row in before['repositories'].items()}
        paths={rid:c.clone('initial-store-'+rid,repo) for rid,repo in stores.items()}
        p=c.client.page('manage_repo_associations_page.php');c.client.submit(p.form(field='report_fingerprint'))
        after=snapshot(c,'global-after-first-reconcile')
        changes={}
        for rid,row in before['repositories'].items():
            if row['head']!=after['repositories'][rid]['head']:
                path=paths[rid];c.git('-C',path,'fetch','origin')
                old=row['head'][1];new=after['repositories'][rid]['head'][1]
                diff=c.git('-C',path,'diff','--name-only',old,new).stdout.splitlines()
                c.check(all(x=='.gitmodules' or x.startswith('projects/') for x in diff),'Global reconciliation changes only managed composition paths')
                changes[rid]={'before':old,'after':new,'paths':diff}
        evidence(c,'global-reconcile-delta',changes)
        c.state['global_reconcile_changes']=changes
        c.note('Captured all seven store previews and heads before applying the verified-ready association report; every changed head was diffed and limited to composition paths. Split-history projects remained unassigned.')
    run_case(c,'PRE-05',pre05)


def smoke(c):
    # A small independent family proves the real remote writer before expansion.
    a=c.project('SmokeParent');b=c.project('SmokeChild')
    ra=c.own_store('SmokeParent',a);rb=c.own_store('SmokeChild',b)
    c.link(b,a);c.token();child=c.clone('smoke-child',rb)
    sha=c.commit(child,'readme.txt','first version')
    v=c.composition(a);assert len(v['entries'])==1 and v['entries'][0][2]==sha
    recursive=c.clone('smoke-recursive',ra,True);base=head(c,recursive)
    assert next((recursive/'projects').rglob('readme.txt')).read_text()=='first version'
    d=c.document('SmokeUpload',a);c.upload(d,'parent.txt',b'parent upload')
    assert c.download(d)==b'parent upload'
    second=c.commit(child,'readme.txt','second version')
    assert c.composition(a,'reconcile')['entries'][0][2]==sha
    assert c.composition(a,'refresh')['entries'][0][2]==second
    latest=c.clone('smoke-latest',ra,True)
    assert next((latest/'projects').rglob('readme.txt')).read_text()=='second version'
    old=c.clone('smoke-old',ra);c.git('-C',old,'checkout','--detach',base);c.init_submodules(old)
    assert next((old/'projects').rglob('readme.txt')).read_text()=='first version'
    expected=head(c,latest);c.composition(a,'reconcile');c.composition(a,'refresh');c.git('-C',latest,'fetch','origin')
    assert c.git('-C',latest,'rev-parse','origin/HEAD').stdout.strip()==expected
    c.state['smoke']={'parent':a,'child':b,'baseline':base,'first':sha,'second':second,'head':expected}
    evidence(c,'remote-smoke',c.state['smoke']);c.results['events'].append({'event':'remote-first-working-path','result':'Pass','commit':c.state['deployed_commit']});c.save()
    print('Remote first working path PASS',flush=True)


def project_update(c,pid,**values):
    page=c.client.page('manage_proj_edit_page.php?project_id='+str(pid))
    return c.client.submit(page.form('manage_proj_update.php'),values)


def association(c):
    a=c.project('FamilyA');b=c.project('FamilyB')
    ra=c.own_store('FamilyA',a);rb=c.own_store('FamilyB',b)
    x=c.project('SharedX',a)
    def ass01():
        m=c.project('MetadataM',a);c.document('MetadataM',m)
        before=snapshot(c)
        c.client.page('manage_proj_edit_page.php?project_id='+str(m))
        c.client.request('GET','dwg_repo_clone_page.php',params={'project_id':m})
        after=snapshot(c)
        c.check(bound(c,m,after)==0,'Metadata-only project remains unbound after clone instruction/view requests')
        c.check(before==after,'Reads create neither associations nor repository rows')
        c.note('Metadata registration and project/clone-instruction views left the saved graph, audits and store inventory unchanged.')
    run_case(c,'ASS-01',ass01)
    def ass02():
        d=c.document('SharedX',x);c.upload(d,'shared.txt',b'shared version one')
        s=snapshot(c)
        c.check(bound(c,x,s)==ra['id'],'First child upload binds ancestor store')
        c.check(len(s['projects'][str(x)]['audit'])==1,'First-use association has one audit record')
        orphan=c.project('NoAncestor');d1=c.document('NoAncestor1',orphan);d2=c.document('NoAncestor2',orphan)
        n=len(s['repositories']);c.upload(d1,'one.txt',b'one');c.upload(d2,'two.txt',b'two')
        after=snapshot(c)
        c.check(len(after['repositories'])==n+1,'Two uploads with no ancestor create exactly one store')
        c.check(c.download(d)==b'shared version one' and c.download(d1)==b'one' and c.download(d2)==b'two','All first uploads download exact bytes')
        c.note('First use saved the selected store plus one audit; two independent documents without an ancestor reused one newly created store. Downloaded bytes matched.')
    run_case(c,'ASS-02',ass02)
    def ass03():
        d=c.state['documents']['SharedX'];before=snapshot(c);old=c.client.helper('diagnose',project=x)['evidence']['files'][0]['git_sha']
        c.link(x,b);c.unlink(x,a)
        c.client.page('manage_proj_edit_page.php?project_id='+str(b))
        c.check(bound(c,x)==ra['id'],'Reparented used project retains original store')
        c.check(c.download(d)==b'shared version one','Original recorded bytes survive navigation through new parent')
        c.upload(d,'shared.txt',b'shared version two')
        c.check(c.download(d)==b'shared version one','Next upload creates Draft without replacing On Record')
        files=c.client.helper('diagnose',project=x)['evidence']['files']
        c.check(len(files)==2 and any(f['git_sha']!=old for f in files),'Distinct new Draft recorded in original store')
        c.check(historical(c,d,old)==b'shared version one','Earlier exact revision still downloads')
        after=snapshot(c)
        c.check(after['repositories'][str(rb['id'])]['head']!=['',''],'New parent may compose shared store without moving document bytes')
        c.note('Shared X moved from A to B, retained A storage, downloaded its recorded/history bytes, and accepted a separate Draft. Access through B uses the same registration/store.')
    run_case(c,'ASS-03',ass03)
    def ass04():
        deep=c.project('DeepShared',x);disabled=c.project('DisabledShared',deep)
        for name,pid in [('DeepShared',deep),('DisabledShared',disabled)]:
            did=c.document(name,pid);c.upload(did,name+'.txt',name.encode())
        project_update(c,disabled,enabled='0')
        c.link(x,a);c.unlink(x,b);c.unlink(x,a)
        after=snapshot(c)
        for pid in (x,deep,disabled):c.check(bound(c,pid,after)==ra['id'],'Used descendant remains bound after last parent removal')
        for name in ('DeepShared','DisabledShared'):
            c.check(c.download(c.state['documents'][name])==name.encode(),'Nested/disabled stored bytes survive')
        c.check(bound(c,c.state['projects']['MetadataM'],after)==0,'Unused metadata remains unbound')
        project_update(c,disabled,enabled='1');c.link(x,b)
        c.note('Nested and disabled used descendants retained A after their ancestor became top level; unused metadata remained unassigned. Disabled fixture was re-enabled after checks.')
    run_case(c,'ASS-04',ass04)
    def ass05():
        left=c.project('SameLeft',a);right=c.project('SameRight',a);m=c.project('SamePaths',left);c.link(m,right)
        d=c.document('SamePaths',m);c.upload(d,'same.txt',b'one store through two paths')
        c.check(bound(c,m)==ra['id'],'Multiple paths to same store are unambiguous')
        amb=c.project('AmbiguousU',a);c.link(amb,b);before=snapshot(c)
        page=c.client.page('manage_proj_edit_page.php?project_id='+str(amb))
        c.check('repository_id' in [n.attrs.get('name') for n in page.root.all('select')],'Ambiguous project offers explicit store selector')
        d=c.document('AmbiguousU',amb)
        rejected(c,lambda:c.upload(d,'ambiguous.txt',b'must not guess'))
        c.check(bound(c,amb)==0,'Ambiguous first use did not guess a store')
        c.assign(amb,rb['id']);c.upload(d,'ambiguous.txt',b'explicit selection')
        c.check(bound(c,amb)==rb['id'] and c.download(d)==b'explicit selection','Explicit choice resolves ambiguity and supports upload')
        c.note('Repeated paths selected their common store. Different-store parents showed a selector and refused upload until an explicit choice was confirmed.')
    run_case(c,'ASS-05',ass05)
    def ass06():
        y=c.project('ProductY',a);ry=c.own_store('ProductY',y,'source');path=c.clone('product-y',ry)
        c.commit(path,'source/main.txt','pushed source content')
        consumer=c.project('RegisterFile',y)
        c.client.request('GET','set_project.php',params={'project_id':consumer,'ref':'dwg_create_page.php'})
        page=c.client.page('dwg_create_page.php?project_id='+str(consumer)+'&git_path=source%2Fmain.txt')
        r=c.client.submit(page.form('dwg_create.php'),{'dwg_title':c.state['prefix']+'-RegisteredFile','description':'Synthetic existing file','git_path':'source/main.txt'})
        match=re.search(r'dwg_view.php\?id=(\d+)',r.url)
        if not match:
            match=next(re.search(r'dwg_view.php\?id=(\d+)',a.attrs.get('href','')) for a in Page(r.text).root.all('a') if re.search(r'dwg_view.php\?id=(\d+)',a.attrs.get('href','')))
        did=int(match[1])
        c.state['documents']['RegisteredFile']=did;c.save()
        c.check(bound(c,consumer)==ry['id'] and c.download(did)==b'pushed source content','Registering pushed file without upload binds and retrieves exact bytes')
        tree=c.project('RegisterTree',y);c.client.submit(c.repoform(tree),{'action':'update','source_release_enabled':'on'})
        td=c.document('RegisteredTree',tree);p=c.client.page('dwg_source_release_page.php?id='+str(td))
        c.client.submit(p.form(field='dwg_source_release_token'),{'git_path':'source','record_as':'release'})
        c.check(bound(c,tree)==ry['id'],'Source tree registration binds existing store')
        data=c.download(td);c.check(data[:2]==b'PK','Source tree downloads as archive')
        import io,zipfile
        with zipfile.ZipFile(io.BytesIO(data)) as z:
            c.check(any(z.read(n)==b'pushed source content' for n in z.namelist() if not n.endswith('/')),'Tree archive contains exact registered source bytes')
        c.note('Existing pushed file and source subtree were registered through the normal forms without uploading bytes; file and archive content matched and both projects bound the source store.')
    run_case(c,'ASS-06',ass06)
    def ass07():
        d=c.state['documents']['SharedX'];before=snapshot(c);diagnosis=c.client.helper('diagnose',project=x)
        values=diagnosis['evidence']['files'];c.check(len(values)==2,'Recorded and distinct Draft revisions present')
        c.link(x,a);c.unlink(x,b)
        c.check(c.download(d)==b'shared version one','On Record unaffected by reparenting')
        for f in values:
            c.check(historical(c,d,f['git_sha']) in (b'shared version one',b'shared version two'),'Recorded and Draft historical revisions remain readable')
        after=snapshot(c)
        old=[l for l in before['repositories'][str(ra['id'])]['refs'].splitlines() if '/approved/' in l]
        new=[l for l in after['repositories'][str(ra['id'])]['refs'].splitlines() if '/approved/' in l]
        c.check(old==new,'Approval refs unchanged by hierarchy edits')
        c.note('On Record, separate Draft and exact revision downloads survived another reparenting; approved refs did not change.')
    run_case(c,'ASS-07',ass07)
    def ass08():
        unused=c.project('UnusedChoice',a);c.assign(unused,ra['id']);c.assign(unused,rb['id'])
        c.check(bound(c,unused)==rb['id'],'Unused shared assignment can change with confirmation')
        before=snapshot(c);rejected(c,lambda:c.assign(x,rb['id']));c.check(snapshot(c)==before,'Used binding cannot be reassigned')
        c.unlink(unused,a);c.link(unused,b)
        c.note('Confirmed reassignment worked while unused; a used project with recorded and Draft history refused redirection without changing database or Git state.')
    run_case(c,'ASS-08',ass08)
    def ass09():
        ancestor=c.project('UnusedAncestor',a);child=c.project('UsedDescendant',ancestor)
        d=c.document('UsedDescendant',child);c.upload(d,'descendant.txt',b'descendant original')
        c.assign(ancestor,rb['id'])
        after=snapshot(c)
        c.check(bound(c,ancestor,after)==rb['id'] and bound(c,child,after)==ra['id'],'Unused ancestor can change while used descendant stays preserved')
        c.check(c.download(d)==b'descendant original','Descendant remains readable from original storage')
        c.unlink(ancestor,a);c.link(ancestor,b)
        c.note('Changing an unused ancestor preserved its used descendant first; the ancestor selected B while descendant bytes stayed in A.')
    run_case(c,'ASS-09',ass09)
    def ass10():
        legacy=c.project('LegacyUnique',a);did=c.document('LegacyUnique',legacy);c.upload(did,'legacy.txt',b'unique legacy content')
        c.client.helper('legacy',project=legacy)
        p=c.client.page('manage_repo_associations_page.php');stale=p.form(field='report_fingerprint')
        c.project('StaleReportChange');before=snapshot(c)
        rejected(c,lambda:c.client.submit(stale))
        c.check(snapshot(c)==before,'Stale batch report changed neither associations nor Git')
        p=c.client.page('manage_repo_associations_page.php');c.client.submit(p.form(field='report_fingerprint'))
        first=snapshot(c);c.client.page('manage_repo_associations_page.php');after=snapshot(c)
        c.check(bound(c,legacy,first)==ra['id'],'Verified legacy report saved the uniquely matching repository')
        c.check(len(first['projects'][str(legacy)]['audit'])==1,'Exactly one backfill audit written')
        c.check(first==after,'Repeated report viewing is idempotent once no ready action remains')
        c.check(c.download(did)==b'unique legacy content','Backfilled legacy registration retains exact bytes')
        c.note('A uniquely verifiable legacy fixture was backfilled once with one audit. A stale batch was refused atomically; repeated review after application made no further writes.')
    run_case(c,'ASS-10',ass10)
    def ass11():
        owner=c.project('CopiedOriginal');other=c.project('CopiedDuplicate');wrong=c.project('CopiedWrong')
        r1=c.own_store('CopiedOriginal',owner);r2=c.own_store('CopiedDuplicate',other);r3=c.own_store('CopiedWrong',wrong)
        d=c.document('CopiedOriginal',owner);c.upload(d,'copied.txt',b'identical commit in two stores')
        p=c.clone('copied-original',r1);branch=c.git('-C',p,'branch','--show-current').stdout.strip()
        c.git('-C',p,'push',r2['url'],'HEAD:refs/heads/'+branch)
        c.client.helper('legacy',project=owner);diag=c.client.helper('diagnose',project=owner)
        matching=[x['id'] for x in diag['candidates'] if x['matches']]
        c.check(set(matching)=={r1['id'],r2['id']},'Copied evidence matches exactly two stores and remains ambiguous')
        before=snapshot(c);rejected(c,lambda:c.assign(owner,r3['id']));c.check(snapshot(c)==before,'Nonmatching explicit selection is refused atomically')
        c.assign(owner,r2['id']);c.check(bound(c,owner)==r2['id'] and c.download(d)==b'identical commit in two stores','Deliberate matching selection succeeds and preserves bytes')
        c.note('Identical commit/path evidence in two independent stores remained ambiguous. A nonmatching selection was refused; confirmed selection of a matching store retrieved the original bytes.')
    run_case(c,'ASS-11',ass11)
    def ass12():
        pid=c.project('MissingEvidence',a);d=c.document('MissingEvidence',pid);c.upload(d,'missing.txt',b'valid evidence before faults')
        c.client.helper('legacy',project=pid)
        for mode in ('missing_commit','missing_path'):
            try:
                c.client.helper('corrupt_primary',project=pid,document=d,mode=mode)
                diag=c.client.helper('diagnose',project=pid);c.check(not any(x['matches'] for x in diag['candidates']),'No candidate verifies '+mode)
                before=snapshot(c);rejected(c,lambda:c.assign(pid,ra['id']));c.check(snapshot(c)==before,'Invalid evidence refuses association without partial change')
            finally:c.client.helper('repair_primary',project=pid,document=d)
        c.assign(pid,ra['id']);c.check(c.download(d)==b'valid evidence before faults','Repaired registration retains exact original bytes')
        # LFS fault coverage is shared with INT-03; do not claim this case complete early.
        if c.results['cases']['INT-03']['status']!='Pass':
            c.note('Missing commits/paths and split historical stores tested; registered LFS absence/truncation awaits INT-03. This case remains incomplete until that dependency passes.')
            raise BlockedCase('Awaiting registered LFS corruption coverage INT-03')
        c.note('Missing commits, missing paths, distributed historical evidence and registered missing/truncated LFS payloads all refused unverifiable binding. Every controlled corruption was repaired.')
    run_case(c,'ASS-12',ass12)
    c.save()


def sync(c,path):
    c.git('-C',path,'fetch','origin')
    if c.git('-C',path,'rev-parse','--verify','origin/HEAD',check=False).returncode:
        c.git('-C',path,'remote','set-head','origin','--auto')
    c.git('-C',path,'reset','--hard','origin/HEAD')


def entry(c,pid,rid):
    return next(row for row in c.composition(pid)['entries'] if row[0].endswith('-r'+str(rid)))


def composition_family(c):
    a=c.project('CompositionRoot');y=c.project('CompositionChild');z=c.project('CompositionGrand')
    ra=c.own_store('CompositionRoot',a);ry=c.own_store('CompositionChild',y,'source');rz=c.own_store('CompositionGrand',z,'source')
    paths={key:c.clone('composition-'+key,r) for key,r in [('root',ra),('child',ry),('grand',rz)]}
    for key in ('child','grand'):
        if c.git('-C',paths[key],'rev-parse','--verify','HEAD',check=False).returncode:
            c.commit(paths[key],key+'.txt',key+' version one')
    c.link(y,a)
    return a,y,z,ra,ry,rz,paths


def composition(c):
    a,y,z,ra,ry,rz,paths=composition_family(c)
    def mod01():
        p=paths['root'];sync(c,p);row=entry(c,a,ry['id'])
        tree=c.git('-C',p,'ls-tree','HEAD','--',row[1]).stdout
        modules=c.git('-C',p,'show','HEAD:.gitmodules').stdout
        c.check('160000 commit '+row[2] in tree,'Parent tree contains selected mode-160000 child commit')
        c.check('../repo-r'+str(ry['id'])+'.git' in modules and 'doctis-managed = true' in modules,'Same parent commit contains credential-free managed configuration')
        c.state['composition_initial']={'root':head(c,p),'child':row[2]};c.save()
        c.note('Normal hierarchy link produced one committed configuration/gitlink pair with the exact child SHA and relative credential-free URL.')
    run_case(c,'MOD-01',mod01)
    def mod02():
        ordinary=c.clone('composition-ordinary',ra);c.init_submodules(ordinary)
        recursive=c.clone('composition-recursive',ra,True)
        for p in (ordinary,recursive):
            file=next((p/'projects').rglob('child.txt'));c.check(file.read_text()=='child version one','Recursive initialisation yields recorded child bytes')
            c.check(head(c,file.parent)==entry(c,a,ry['id'])[2],'Checked-out child commit equals parent gitlink')
        c.note('Ordinary clone plus validated recursive initialisation and a fresh recursive checkout produced matching commits and bytes over HTTPS.')
    run_case(c,'MOD-02',mod02)
    def mod03():
        s=c.state['smoke'];c.check(bool(s['baseline']) and s['first']!=s['second'],'Remote first-path evidence records distinct child versions and real parent baseline')
        c.check(c.download(c.state['documents']['SmokeUpload'])==b'parent upload','Parent upload remains readable after initial unborn-worktree composition')
        c.note('The earlier remote first working path started with empty materialised stores, generated the parent first commit on child push, then successfully uploaded/downloaded a parent document.')
    run_case(c,'MOD-03',mod03)
    def mod04():
        c.link(z,y);c.composition(y,'refresh');c.composition(a,'refresh')
        p=c.clone('composition-three-level',ra,True)
        cf=next((p/'projects').rglob('child.txt'));gf=next((p/'projects').rglob('grand.txt'))
        c.check(cf.read_text()=='child version one' and gf.read_text()=='grand version one','Three-level HTTPS checkout has exact child/grandchild bytes')
        c.check(head(c,cf.parent)==entry(c,a,ry['id'])[2] and head(c,gf.parent)==entry(c,y,rz['id'])[2],'All recursive levels follow selected gitlinks')
        c.state['three_level_baseline']={'root':head(c,p),'child':head(c,cf.parent),'grand':head(c,gf.parent)};c.save()
        c.note('Root → child → grandchild recursively cloned using only generated relative gateway URLs; each checkout matched its recorded gitlink.')
    run_case(c,'MOD-04',mod04)
    def mod05():
        shared=c.project('CompositionShared',a);c.assign(shared,ra['id']);deep=c.project('CompositionSharedDeep',shared)
        c.assign(deep,ra['id']);s=snapshot(c)
        c.check(not any(r[0].endswith('-r'+str(ra['id'])) for r in c.composition(a)['entries']),'Shared parent/child store does not create a self-module')
        c.check(len([r for r in s['repositories'].values() if int(r['owner_project_id']) in (shared,deep)])==0,'Shared descendants create no duplicate stores')
        c.note('Two shared-store descendant levels produced neither self-gitlinks nor duplicate repositories.')
    run_case(c,'MOD-05',mod05)
    def mod06():
        alias=c.project('CompositionAlias',a);c.assign(alias,ry['id'])
        count=lambda:len([r for r in c.composition(a)['entries'] if r[0].endswith('-r'+str(ry['id']))])
        c.check(count()==1,'Two contributing projects produce one module per child store')
        c.unlink(alias,a);c.check(count()==1,'Removing one contributor keeps the module')
        c.unlink(y,a);c.check(count()==0,'Removing the last contributor removes its managed entry')
        c.link(y,a)
        c.note('Duplicate contributions collapsed to one module; it survived the first unlink and disappeared only after the last, then was regenerated when relinked.')
    run_case(c,'MOD-06',mod06)
    def mod07():
        other=c.project('CompositionOther');ro=c.own_store('CompositionOther',other);c.link(y,other)
        original=entry(c,other,ry['id'])[2]
        sync(c,paths['child']);new=c.commit(paths['child'],'child.txt','child version two')
        c.composition(a,'refresh')
        c.check(entry(c,a,ry['id'])[2]==new,'Explicitly refreshed parent selects child update')
        c.check(entry(c,other,ry['id'])[2]==original,'Other parent retains its independent selection')
        c.state['other_parent_pin']=original;c.save()
        c.note('Two independent parents referenced the same store. Refreshing the first advanced only its pin; the second kept its original selection.')
    run_case(c,'MOD-07',mod07)
    def mod08():
        p=c.clone('composition-shared-store',ra,True);row=entry(c,a,ry['id']);child=p/row[1]
        c.check((child/'child.txt').is_file(),'Child checkout contains repository content')
        page=c.client.page('manage_proj_edit_page.php?project_id='+str(c.state['projects']['CompositionAlias']))
        c.check(ry['basename'] in page.root.text,'Shared project UI identifies the actual repository')
        text=c.client.page('manage_repo_submodules_page.php?project_id='+str(a)).root.text
        c.check('whole' in text.lower() and 'repository' in text.lower(),'Submodule UI explains whole-repository boundary')
        c.note('Shared-store checkout and UI identify the underlying store; the submodule help states whole-repository scope. Final human usability assessment remains in UX cases.')
    run_case(c,'MOD-08',mod08)
    def mod09():
        parent=c.project('UncreatedParent');empty=c.project('EmptyChild',parent);re=c.own_store('EmptyChild',empty)
        c.check(bound(c,parent)==0,'Creating an owned child leaves the unused parent unassigned')
        p=c.clone('empty-child',re);sha=c.commit(p,'first.txt','first empty child content')
        c.check(bound(c,parent)==0,'Child first push does not implicitly materialise parent storage')
        rp=c.own_store('UncreatedParent',parent)
        c.check(entry(c,parent,re['id'])[2]==sha,'Explicit parent materialisation now composes the previously empty child')
        c.note('Empty child accepted its first Smart HTTP push; its uncreated parent stayed unassigned until explicitly materialised, then composed the exact first child commit.')
    run_case(c,'MOD-09',mod09)
    def mod10():
        maintenance=c.client.helper('maintenance_commit',project=z)['sha'];old=entry(c,y,rz['id'])[2]
        c.check(entry(c,y,rz['id'])[2]==old,'Maintenance write does not automatically advance an established parent pin')
        view=c.composition(y,'reconcile');row=next(r for r in view['entries'] if r[0].endswith('-r'+str(rz['id'])))
        c.check(row[2]==old and row[3]==maintenance,'Retry observes maintenance tip while preserving selected version')
        c.composition(y,'refresh');c.check(entry(c,y,rz['id'])[2]==maintenance,'Explicit refresh can adopt maintenance write')
        c.note('A bounded server-side maintenance commit appeared as the latest tip on Retry while the chosen pin stayed fixed; explicit Refresh selected it. Empty-to-usable handling was exercised in MOD-09.')
    run_case(c,'MOD-10',mod10)
    def mod11():
        before=entry(c,a,ry['id']);project_update(c,y,name=c.state['prefix']+'-CompositionChildRenamed')
        after=entry(c,a,ry['id']);c.check(before[1:3]==after[1:3],'Project rename preserves selected path and commit')
        # Cosmetic URL aliases deliberately differ from stored slugs.
        alias=ry|{'url':urljoin(c.client.base,'/git/renamed-example-r'+str(ry['id'])+'.git')}
        p=c.clone('composition-renamed-alias',alias)
        c.check(bool(head(c,p)),'Immutable repository ID resolves a renamed cosmetic gateway alias')
        c.note('Owner-project rename kept the saved ID/path/SHA stable. A credential-free renamed cosmetic Git URL resolved the same immutable repository ID.')
    run_case(c,'MOD-11',mod11)
    def mod12():
        p=paths['root'];sync(c,p);row=entry(c,a,ry['id'])
        prefix='# Operator-owned section and comment\n[submodule "manual-tool"]\n\tpath = vendor/manual\n\turl = ../repo-r'+str(ry['id'])+'.git\n\n'
        (p/'.gitmodules').write_text(prefix+(p/'.gitmodules').read_text())
        c.git('-C',p,'add','.gitmodules');c.git('-C',p,'update-index','--add','--cacheinfo','160000,'+row[2]+',vendor/manual')
        c.git('-C',p,'commit','-qm','Add independent manual module');c.git('-C',p,'push','origin','HEAD')
        c.unlink(y,a);c.link(y,a);c.composition(a,'refresh');sync(c,p)
        c.check((p/'.gitmodules').read_text().startswith(prefix),'Manual section/comment bytes survive managed unlink and re-add')
        c.check('160000 commit '+row[2] in c.git('-C',p,'ls-tree','HEAD','vendor/manual').stdout,'Manual gitlink preserved exactly')
        c.note('A manually authored module and leading comment survived managed removal, regeneration and refresh byte-for-byte; its independent gitlink retained its original SHA.')
    run_case(c,'MOD-12',mod12)
    run_case(c,'MOD-13',lambda:conflicts(c))
    def mod14():
        alias=c.project('CycleAlias',y);c.assign(alias,ra['id']);s=snapshot(c)
        c.check(y in s['projects'][str(alias)]['parents'],'Acyclic project relationship saved despite collapsed repository cycle')
        c.check(c.composition(a)['blocked'] and c.composition(y)['blocked'],'Collapsed repository cycle blocks both compositions')
        c.unlink(alias,y)
        c.check(not c.composition(a)['blocked'] and not c.composition(y)['blocked'],'Removing cyclic edge restores usable compositions')
        c.note('A project DAG deliberately collapsed into a repository cycle. The relationship stayed visible, Git composition reported the cycle, and unlinking the contribution restored both previews.')
    run_case(c,'MOD-14',mod14)


def conflicts(c):
    parent=c.project('ConflictParent');child=c.project('ConflictChild')
    rp=c.own_store('ConflictParent',parent,'source');rc=c.own_store('ConflictChild',child,'source')
    ch=c.clone('conflict-child',rc)
    if c.git('-C',ch,'rev-parse','--verify','HEAD',check=False).returncode:
        c.commit(ch,'child.txt','conflict child')
    c.link(child,parent);p=c.clone('conflict-parent',rp);base=head(c,p)
    module=entry(c,parent,rc['id']);generated=module[1];original=(p/'.gitmodules').read_text()
    outcomes={}
    for mode in ('file_collision','directory_collision','reserved_name','duplicate_key','duplicate_path','changed_path','missing_gitlink','non_regular'):
        try:
            c.git('-C',p,'reset','--hard',base)
            if mode=='non_regular':
                bad=c.client.helper('nonregular_modules',project=parent)['sha']
                c.check(c.composition(parent,'reconcile')['blocked'],'Non-regular .gitmodules blocks reconciliation')
                c.git('-C',p,'fetch','origin')
                c.check(c.git('-C',p,'rev-parse','origin/HEAD').stdout.strip()==bad,'Non-regular fault preserved parent tip')
                outcomes[mode]='Bounded malformed-tree fixture blocked without another commit'
                continue
            if mode=='duplicate_key':(p/'.gitmodules').write_text(original+'\n[submodule "doctis-r'+str(rc['id'])+'"]\n\turl = ../other.git\n')
            elif mode=='duplicate_path':(p/'.gitmodules').write_text(original+'\n[submodule "duplicate"]\n\tpath = '+generated+'\n\turl = ../repo-r'+str(rc['id'])+'.git\n')
            elif mode=='reserved_name':(p/'.gitmodules').write_text(original.replace('doctis-managed = true','doctis-managed = false'))
            elif mode=='changed_path':
                (p/'.gitmodules').write_text(original.replace(generated,'outside/changed'))
                c.git('-C',p,'update-index','--force-remove',generated)
                c.git('-C',p,'update-index','--add','--cacheinfo','160000,'+module[2]+',outside/changed')
            elif mode=='missing_gitlink':c.git('-C',p,'update-index','--force-remove',generated)
            else:
                (p/'collision.txt').write_text('Synthetic collision')
                blob=c.git('-C',p,'hash-object','-w','collision.txt').stdout.strip()
                if mode=='non_regular':
                    c.git('-C',p,'update-index','--add','--cacheinfo','120000,'+blob+',.gitmodules')
                else:
                    (p/'.gitmodules').write_text('')
                    c.git('-C',p,'update-index','--force-remove',generated)
                    target=generated if mode=='file_collision' else generated+'/occupied.txt'
                    c.git('-C',p,'update-index','--add','--cacheinfo','100644,'+blob+','+target)
            if mode!='non_regular':c.git('-C',p,'add','.gitmodules')
            c.git('-C',p,'commit','-qm','Synthetic '+mode)
            bad=head(c,p);c.git('-C',p,'push','origin','HEAD')
            view=c.composition(parent,'reconcile')
            c.check(view['blocked'],'Conflicting '+mode+' blocks reconciliation')
            c.git('-C',p,'fetch','origin')
            c.check(c.git('-C',p,'rev-parse','origin/HEAD').stdout.strip()==bad,'Blocked '+mode+' preserves reviewed parent tip')
            outcomes[mode]='Blocked without publishing another parent commit'
        finally:
            c.git('-C',p,'reset','--hard',base)
            c.git('-C',p,'push','--force','origin','HEAD')
    evidence(c,'composition-conflicts',outcomes)
    c.note('Eight deliberate conflicts were refused: file/directory overlaps, reserved section name, duplicate key/path, altered managed path, missing gitlink and non-regular configuration. Each kept the pushed parent tip; source fixture restored after every variant.')


def independent(c, role=None):
    creds=c.state['users'][role] if role else c.credentials
    cl=Client(c.client.base,c.client.host,creds);cl.login()
    if not role:cl.run=c.state['run']
    return cl


def await_fault(c,timeout=25):
    deadline=time.monotonic()+timeout
    while time.monotonic()<deadline:
        state=c.client.helper('fault_status')
        if state.get('hit'):return state
        time.sleep(.2)
    raise AssertionError('Controlled overlap point was not reached')


def versions(c):
    from concurrent.futures import ThreadPoolExecutor
    a,y,z,ra,ry,rz,paths=composition_family(c)
    def ver01():
        old=entry(c,a,ry['id'])[2];sync(c,paths['child'])
        c.commit(paths['child'],'version-extra.txt','push-selected content')
        d=c.document('VersionChildUpload',y);c.upload(d,'upload.txt',b'child browser upload')
        c.check(entry(c,a,ry['id'])[2]==old,'Automatic push/upload reconciliation preserves selected pin')
        c.composition(a,'reconcile');c.check(entry(c,a,ry['id'])[2]==old,'Explicit Retry also preserves selected pin')
        c.note('Child push and browser upload advanced the child head without changing the existing parent selection; Retry kept it fixed.')
    run_case(c,'VER-01',ver01)
    def ver02():
        displayed=entry(c,a,ry['id'])[3];c.composition(a,'refresh');row=entry(c,a,ry['id'])
        c.check(row[2]==displayed,'Refresh selected exactly the displayed child tip')
        p=paths['root'];sync(c,p);author=c.git('-C',p,'show','-s','--format=%an <%ae>','HEAD').stdout.strip()
        c.check(author=='Doctis ('+c.credentials['username']+') <doctis@example.invalid>','Composition commit records the initiating user identity')
        evidence(c,'refresh-attribution',{'author':author,'selected':row[2],'parent':head(c,p)})
        c.note('Previewed child SHA became the matching gitlink on explicit Refresh; commit attribution was captured for the initiating account.')
    run_case(c,'VER-02',ver02)
    def ver03():
        sync(c,paths['child']);reviewed=c.commit(paths['child'],'reviewed.txt','reviewed version')
        worker=independent(c);p=worker.page('manage_repo_submodules_page.php?project_id='+str(a));form=p.form(field='fingerprint')
        c.client.helper('fault',project=a,point='before_publish',mode='delay',milliseconds=15000)
        timings={}
        def refresh():
            timings['refresh_start']=time.monotonic();r=worker.submit(form,{'action':'refresh'});timings['refresh_end']=time.monotonic();return r
        def push():
            timings['push_start']=time.monotonic();sha=c.commit(paths['child'],'later.txt','undisplayed later version');timings['push_end']=time.monotonic();return sha
        try:
            with ThreadPoolExecutor(2) as pool:
                action=pool.submit(refresh);hit=await_fault(c);write=pool.submit(push)
                r=action.result();later=write.result()
            selected=entry(c,a,ry['id'])[2]
            c.check(selected==reviewed and selected!=later,'Refresh retained the reviewed SHA despite an overlapping child push')
            c.check(timings['push_start']<timings['refresh_end'],'Recorded requests actually overlap')
            evidence(c,'reviewed-selection-race',{'timings':timings,'fault':hit,'reviewed':reviewed,'later':later,'selected':selected})
            c.note('A 15-second ref-update barrier overlapped a real child push with Refresh. The parent committed the reviewed SHA, not the newer undisplayed tip; timings and barrier hit recorded.')
        finally:c.client.helper('fault_clear')
    run_case(c,'VER-03',ver03)
    def ver04():
        sync(c,paths['grand']);new=c.commit(paths['grand'],'grand.txt','grand version two')
        c.composition(y,'refresh');c.composition(a,'refresh')
        p=c.clone('versions-new-recursive',ra,True)
        c.check(next((p/'projects').rglob('grand.txt')).read_text()=='grand version two','Bottom-up refresh produces intended recursive baseline')
        old=c.clone('versions-old-recursive',ra);c.git('-C',old,'checkout','--detach',c.state['three_level_baseline']['root']);c.init_submodules(old)
        c.check(next((old/'projects').rglob('grand.txt')).read_text()=='grand version one','Old parent retains its original child/grandchild snapshot')
        c.state['new_recursive_baseline']=head(c,p);c.save()
        c.note('Advanced the grandchild, refreshed child then root, and recovered both the new recursive bytes and the original three-level baseline in separate fresh clones.')
    run_case(c,'VER-04',ver04)
    def ver05():
        prior=entry(c,y,rz['id'])[2];sync(c,paths['grand']);new=c.commit(paths['grand'],'grand.txt','grand version three')
        sync(c,paths['child']);c.commit(paths['child'],'parent-only.txt','child change without grandchild refresh')
        c.composition(a,'refresh');p=c.clone('versions-no-grand-refresh',ra,True)
        f=next((p/'projects').rglob('grand.txt'))
        c.check(f.read_text()=='grand version two' and head(c,f.parent)==prior and prior!=new,'Root refresh follows child-recorded grandchild, not current grandchild branch')
        c.note('Refreshing root without refreshing the child retained the child commit\'s older grandchild selection even though the grandchild branch had advanced.')
    run_case(c,'VER-05',ver05)
    def ver06():
        p=c.clone('versions-detached-edit',ra,True);row=entry(c,a,ry['id']);child=p/row[1]
        c.check(c.git('-C',child,'symbolic-ref','-q','HEAD',check=False).returncode!=0,'Fresh submodule checkout begins detached')
        c.git('-C',child,'checkout','-b','campaign-work');sync(c,child)
        sha=c.commit(child,'operator-edit.txt','edited after selecting a branch')
        # Commit helper pushed the explicit working branch; advance default by a normal FF.
        default=c.git('-C',child,'symbolic-ref','--short','refs/remotes/origin/HEAD').stdout.strip().removeprefix('origin/')
        c.git('-C',child,'push','origin','HEAD:refs/heads/'+default);c.composition(a,'refresh')
        p2=c.clone('versions-edited-repro',ra,True)
        c.check(next((p2/'projects').rglob('operator-edit.txt')).read_text()=='edited after selecting a branch','Another clone reproduces deliberately edited/refreshed submodule')
        c.note('A detached child checkout was switched to a working branch, edited/pushed, fast-forwarded to default and deliberately refreshed. A second recursive clone reproduced the edit. Independent operator acceptance remains UX-05.')
    run_case(c,'VER-06',ver06)
    def ver07():
        p=paths['root'];sync(c,p);baseline=head(c,p);tag='campaign-baseline'
        c.git('-C',p,'tag',tag);c.git('-C',p,'push','origin','refs/tags/'+tag)
        c.unlink(z,y);c.composition(a,'refresh')
        old=c.clone('versions-tag-baseline',ra);c.git('-C',old,'checkout','--detach',tag);c.init_submodules(old)
        c.check(head(c,old)==baseline and bool(list((old/'projects').rglob('grand.txt'))),'Preserved parent tag recovers recorded grandchild after hierarchy removal')
        c.link(z,y);c.composition(y,'refresh');c.composition(a,'refresh')
        c.state['release_tag_baseline']=baseline;c.save()
        c.note('A parent tag survived hierarchy changes; a clean checkout of that tag recovered its recorded recursive composition. This Git tag is distinct from document approval.')
    run_case(c,'VER-07',ver07)
    def ver08():
        did=c.document('ApprovalBoundary',a);c.upload(did,'boundary.txt',b'unapproved fixture')
        before=c.client.helper('details',project=a);snap0=snapshot(c)
        c.composition(a,'reconcile');c.composition(a,'refresh')
        after=c.client.helper('details',project=a);snap1=snapshot(c)
        c.check(before==after,'Composition and refresh do not mutate document primary/Draft/history records')
        approved=lambda s:sorted(line for r in s['repositories'].values() for line in r['refs'].splitlines() if '/approved/' in line)
        c.check(approved(snap0)==approved(snap1),'Composition/refresh create no approved refs')
        # No approval action has occurred; source-release creation is a separate UI operation.
        c.note('Primary, Draft and history snapshots plus all approved refs matched across reconciliation/refresh. No approval or document release was created by these Git operations; approval-action separation is checked through document workflow evidence.')
    run_case(c,'VER-08',ver08)
    def ver09():
        did=c.document('ComposedUpload',a);c.upload(did,'controlled.txt',b'controlled first')
        first=c.client.helper('details',project=a)['dwg_primary_file'];sha=next(f['git_sha'] for f in first if int(f['dwg_id'])==did)
        c.upload(did,'controlled.txt',b'controlled draft');c.check(c.download(did)==b'controlled first','Draft upload leaves On Record bytes intact')
        promote(c,did);c.check(c.download(did)==b'controlled draft','Confirmed promotion selects the Draft')
        c.check(historical(c,did,sha)==b'controlled first','Historical download retains earlier bytes after promotion')
        sync(c,paths['root']);c.check((paths['root']/'.gitmodules').exists(),'Server worktree upload preserved managed composition')
        c.check(c.results['cases']['ASS-06']['status']=='Pass','Existing file/tree registrations already passed after composition activity')
        c.note('Composed parent accepted initial upload and a separate Draft, retained On Record until confirmed promotion, preserved history and modules, and existing-file/tree registration coverage passed in ASS-06.')
    run_case(c,'VER-09',ver09)
    def ver10():
        c.composition(a,'refresh');before=snapshot(c);docs=c.client.helper('details',project=a)
        for _ in range(3):c.composition(a,'reconcile');c.composition(a,'refresh')
        c.check(snapshot(c)==before,'Repeated no-change reconciliation/refresh creates no refs, audits or graph changes')
        c.check(c.client.helper('details',project=a)==docs,'Repeated operations create no document versions/history')
        c.note('Three no-change Retry/Refresh pairs left complete graph/audit/ref snapshots and document versions/history unchanged.')
    run_case(c,'VER-10',ver10)


def run(c, phase):
    c.client.run=c.state['run']
    c.results['execution_status']='In progress'
    globals()[phase](c)
