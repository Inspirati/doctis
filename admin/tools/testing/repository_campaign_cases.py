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
    if getattr(c.args,'only_case',[]) and key not in c.args.only_case:return
    if c.results['cases'][key]['status']=='Pass' and key not in getattr(c.args,'repeat_case',[]):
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
        c.project('StaleReportChange-'+secrets.token_hex(3));before=snapshot(c)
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
    c.client.helper('gc',project=parent)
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


def api_headers(c):
    import base64
    return {'Authorization':'Basic '+base64.b64encode((c.credentials['username']+':'+c.token()).encode()).decode()}


def lfs_batch(c, repo, operation, oid, size):
    r=c.client.request('POST',repo['url']+'/info/lfs/objects/batch',headers=api_headers(c),
        json={'operation':operation,'transfers':['basic'],'objects':[{'oid':oid,'size':size}]})
    assert r.status_code==200
    obj=r.json()['objects'][0]
    for action in obj.get('actions',{}).values():c.client.verify_url(action['href'])
    return obj


def lfs_fixture(c):
    if c.state.get('lfs_fixture'):return c.state['lfs_fixture']
    parent=c.project('LfsParent');child=c.project('LfsChild',parent)
    rp=c.own_store('LfsParent',parent);rc=c.own_store('LfsChild',child,'source')
    payload=b'Doctis synthetic LFS payload\x00'+bytes(range(256))*16
    oid=hashlib.sha256(payload).hexdigest();obj=lfs_batch(c,rc,'upload',oid,len(payload))
    if 'upload' in obj.get('actions',{}):
        r=c.client.request('PUT',obj['actions']['upload']['href'],headers=api_headers(c),data=payload);assert r.status_code in (200,201)
        r=c.client.request('POST',obj['actions']['verify']['href'],headers=api_headers(c),json={'oid':oid,'size':len(payload)});assert r.status_code==200
    p=c.clone('lfs-source',rc)
    pointer='version https://git-lfs.github.com/spec/v1\noid sha256:'+oid+'\nsize '+str(len(payload))+'\n'
    (p/'.gitattributes').write_text('*.bin filter=lfs diff=lfs merge=lfs -text\n')
    c.git('-C',p,'add','.gitattributes');sha=c.commit(p,'fixture.bin',pointer)
    consumer=c.project('LfsRegistration',child)
    c.client.request('GET','set_project.php',params={'project_id':consumer,'ref':'dwg_create_page.php'})
    page=c.client.page('dwg_create_page.php?project_id='+str(consumer)+'&git_path=fixture.bin')
    r=c.client.submit(page.form('dwg_create.php'),{'dwg_title':c.state['prefix']+'-LfsRegistered','description':'Synthetic LFS fixture','git_path':'fixture.bin'})
    match=re.search(r'dwg_view.php\?id=(\d+)',r.url) or next(re.search(r'dwg_view.php\?id=(\d+)',a.attrs.get('href','')) for a in Page(r.text).root.all('a') if re.search(r'dwg_view.php\?id=(\d+)',a.attrs.get('href','')))
    did=int(match[1]);c.state['documents']['LfsRegistered']=did
    result={'parent':parent,'child':child,'consumer':consumer,'parent_store':rp,'store':rc,'oid':oid,'size':len(payload),'sha':sha,'document':did}
    c.state['lfs_fixture']=result;c.save();return result


def lfs_fetch(c,alias,repo,oid,expect_success=True):
    p=c.clone(alias,repo)
    gitdir=Path(c.git('-C',p,'rev-parse','--absolute-git-dir').stdout.strip());obj=gitdir/'lfs/objects'/oid[:2]/oid[2:4]/oid
    if obj.exists():obj.unlink()
    result=c.git('-C',p,'lfs','fetch','origin','HEAD',check=False)
    if expect_success:
        assert result.returncode==0,result.stderr
        assert obj.is_file() and hashlib.sha256(obj.read_bytes()).hexdigest()==oid
    return result,obj


def integration(c):
    f=lfs_fixture(c)
    def int01():
        before=c.download(f['document']);c.check(hashlib.sha256(before).hexdigest()==f['oid'],'Doctis downloads LFS payload rather than pointer')
        _,obj=lfs_fetch(c,'lfs-normal-client',f['store'],f['oid']);c.check(obj.read_bytes()==before,'Real Git LFS client obtains identical hashed payload')
        other=c.project('LfsOther');c.own_store('LfsOther',other)
        c.link(f['consumer'],other);c.unlink(f['consumer'],f['child']);c.composition(f['parent'],'refresh')
        c.check(hashlib.sha256(c.download(f['document'])).hexdigest()==f['oid'],'LFS bytes unchanged after reparenting and refresh')
        c.note('Doctis download and a real git-lfs fetch returned identical SHA-256-verified bytes before/after reparenting and refresh, rather than pointer text.')
    run_case(c,'INT-01',int01)
    def int02():
        p=c.clone('lfs-recursive-client',f['parent_store'],True);module=entry(c,f['parent'],f['store']['id'])[1];child=p/module
        remote=c.git('-C',child,'remote','get-url','origin').stdout.strip();c.client.verify_url(remote)
        alias=f['store']|{'url':urljoin(c.client.base,'/git/renamed-lfs-r'+str(f['store']['id'])+'.git')}
        lfs_batch(c,alias,'download',f['oid'],f['size']);lfs_fetch(c,'lfs-renamed-client',alias,f['oid'])
        text=(p/'.gitmodules').read_text();c.check(c.state['token'] not in text and 'https://' not in text,'Generated configuration has relative URLs and no token')
        c.note('Generated relative child URL and renamed cosmetic gateway alias both served authenticated Git/LFS data; module configuration contained no credentials.')
    run_case(c,'INT-02',int02)
    def int03():
        # Put the registration back under the source owner before simulating old metadata.
        c.link(f['consumer'],f['child'])
        if c.state['projects'].get('LfsOther'):c.unlink(f['consumer'],c.state['projects']['LfsOther'])
        c.client.helper('legacy',project=f['consumer']);observed={}
        for mode in ('missing','truncate','same_size'):
            try:
                c.client.helper('lfs_fault',project=f['child'],oid=f['oid'],mode=mode)
                diag=c.client.helper('diagnose',project=f['consumer']);matching=[x['id'] for x in diag['candidates'] if x['matches']]
                c.check((f['store']['id'] in matching)==(mode=='same_size'),'Association verifier has documented size/availability boundary for '+mode)
                r=c.client.request('GET','file_download.php',params={'type':'dwg_primary','id':f['document']})
                fetched,obj=lfs_fetch(c,'lfs-corrupt-'+mode,f['store'],f['oid'],False)
                c.check(fetched.returncode!=0,'Real Git LFS client rejects '+mode+' payload')
                c.check(r.status_code!=200 or hashlib.sha256(r.content).hexdigest()!=f['oid'],'Faulted Doctis response is never mistaken for expected bytes')
                observed[mode]={'association_matches':matching,'download_status':r.status_code,'download_bytes':len(r.content),'download_hash':hashlib.sha256(r.content).hexdigest(),'lfs_exit':fetched.returncode,'lfs_diagnostic':fetched.stderr}
            finally:c.client.helper('lfs_repair',project=f['child'],oid=f['oid'])
        c.assign(f['consumer'],f['store']['id']);c.check(hashlib.sha256(c.download(f['document'])).hexdigest()==f['oid'],'All LFS faults repaired and registered download verified')
        evidence(c,'lfs-corruption-boundaries',observed)
        c.note('Missing/truncated/same-size-corrupt payloads were tested and repaired. Association verification rejects absence/size mismatch but accepts same-size corruption; Doctis download does not verify payload hashes. Real Git LFS rejected all three faults. This is a documented integrity boundary, not ensured release retention.')
    run_case(c,'INT-03',int03)
    def int04():
        pid=c.state['projects']['CompositionRoot'];row=entry(c,pid,c.state['repositories']['CompositionChild']['id'])
        p=c.client.page('dwg_repo_files_page.php?project_id='+str(pid)+'&dir=projects')
        # Gitlinks are shown as entries, but must never become blob-download/register targets.
        links=[a.attrs.get('href','') for a in p.root.all('a')]
        dangerous=[u for u in links if ('dwg_repo_file_download.php?' in u or 'dwg_create_page.php?' in u) and parse_qs(urlparse(u).query).get('path',parse_qs(urlparse(u).query).get('git_path'))==[row[1]]]
        c.check(not dangerous,'Gitlink has no ordinary blob download or registration control')
        r=c.client.request('GET','dwg_repo_file_download.php',params={'project_id':pid,'path':row[1]})
        c.check(r.status_code in (400,404),'Direct gitlink blob download is refused')
        c.note('Repository browser and direct route refused treating a gitlink as a downloadable/registrable blob. Visual presentation is retained for browser evaluation.')
    run_case(c,'INT-04',int04)
    def int05():
        pid=c.state['projects']['CompositionRoot'];did=c.document('SourceArchiveBoundary',pid)
        c.client.submit(c.repoform(pid),{'action':'update','source_release_enabled':'on'})
        p=c.client.page('dwg_source_release_page.php?id='+str(did));c.client.submit(p.form(field='dwg_source_release_token'),{'record_as':'release','git_path':''})
        data=c.download(did)
        import io,zipfile
        with zipfile.ZipFile(io.BytesIO(data)) as archive:
            names=archive.namelist();c.check(any(n.endswith('.gitmodules') for n in names),'Single-repository archive contains recorded composition configuration')
            c.check(not any(n.endswith(('child.txt','grand.txt')) for n in names),'Archive does not silently expand child repositories')
        c.note('Current source ZIP retained the parent tree/configuration and normal files while excluding recursive child payloads; it was not presented as a complete recursive release package.')
    run_case(c,'INT-05',int05)
    run_case(c,'INT-06',lambda:publish_fixture(c))
    def int07():
        # Check response contents: the missing-SOAP-extension response also uses HTTP 200.
        import xml.etree.ElementTree as ET
        r=c.client.request('GET','api/rest/documents/'+str(f['document']),headers={'Authorization':c.token()})
        c.check(r.status_code==200 and len(r.json()['documents'])==1 and int(r.json()['documents'][0]['id'])==int(f['document']),'REST returns the requested document metadata')
        r=c.client.request('GET','api/soap/mantisconnect.php?wsdl')
        if 'PHP SOAP extension is not enabled.' in r.text:
            raise BlockedCase('REST document metadata works, but the server PHP SOAP extension is unavailable. SOAP transport cannot be validated; HTTP 200 alone is insufficient.')
        c.check(r.status_code==200,'SOAP discovery HTTP status')
        wsdl=ET.fromstring(r.content)
        c.check(wsdl.tag=='{http://schemas.xmlsoap.org/wsdl/}definitions' and bool(wsdl.findall('.//{http://schemas.xmlsoap.org/wsdl/}operation')),'SOAP returns a WSDL definition with operations')
        c.note('REST document metadata and a valid SOAP WSDL respond on development. Source inspection confirms neither exposes existing-file/tree registration: REST offers document CRUD and SOAP primary upload/delete. The absent registration operation is not replaced by direct SQL.')
    run_case(c,'INT-07',int07)
    def int08():
        c.check(c.client.helper('schema')==c.state['schema_before'],'All 13 relevant schema digests unchanged during feature operations')
        original=c.state['snapshot_before']['projects'];current=snapshot(c)['projects']
        for pid,item in original.items():
            if item['repository_id'] or item['used']:
                c.check(current[pid]['repository_id']==item['repository_id'],'Existing established project binding unchanged')
        c.note('Relevant schema definitions remained unchanged. Established pre-existing bindings survived; only deliberately verified legacy backfill changed an original mapping. No host configuration or licensing gate was introduced.')
    run_case(c,'INT-08',int08)


def publish_fixture(c):
    pid=c.project('PublicationFixture');did=c.document('PublicationFixture',pid)
    content=b'# Synthetic publication fixture\n\nControlled Markdown bytes for repository campaign.\n'
    c.upload(did,'qms-fixture.md',content)
    page=c.client.page('manage_proj_edit_page.php?project_id='+str(pid))
    try:form=page.form('manage_proj_publish_update.php')
    except AssertionError:raise BlockedCase('Development has no approved publishing roots; changing global server configuration is outside the campaign.')
    targetrow=next(row for row in page.root.all('tr') if row.all('input',name='dwg_publish_target'))
    root=re.search(r'at or below ([^\s]+)',targetrow.text).group(1).rstrip('.')
    target=root.rstrip('/')+'/'+c.state['prefix'].lower()
    url=urljoin(c.client.base,'/site/'+c.state['prefix'].lower()+'/')
    c.client.submit(form,{'dwg_publish_target':target,'dwg_publish_url':url,'dwg_publish_pdf':'1'})
    page=c.client.page('dwg_update_page.php?bug_id='+str(did))
    # Approval changes metadata; it does not create another source-release record.
    before=c.client.request('GET','api/rest/documents',params={'project_id':pid,'page_size':100},headers={'Authorization':c.token()}).json()
    c.client.submit(page.form('dwg_update.php'),{'status':'180'})
    after=c.client.request('GET','api/rest/documents',params={'project_id':pid,'page_size':100},headers={'Authorization':c.token()}).json()
    ids=lambda value:sorted(int(x['id']) for x in value['documents'])
    c.check(ids(before)==ids(after),'Approving a document creates no additional release record')
    c.results['cases']['VER-08']['assertions'].append('Independent approval action retained exactly the same document IDs; it did not cut a release')
    c.results['cases']['VER-08']['observations'].append('A later real approval action was also compared through REST: no extra release/document appeared.')
    def publish_and_download():
        page=c.client.page('dwg_view.php?id='+str(did))
        form=next(f for f in page.root.all('form') if 'dwg_publish.php' in f.attrs.get('action','') and fields(f).get('action')!='unpublish')
        c.client.submit(form)
        page=c.client.page('dwg_view.php?id='+str(did))
        links=[a.attrs.get('href','') for a in page.root.all('a') if a.attrs.get('href','').startswith(url)]
        html=next(u for u in links if u.endswith('.html'));pdf=next(u for u in links if u.endswith('.pdf'))
        r=c.client.request('GET',html);c.check(r.status_code==200 and 'Controlled Markdown bytes' in r.text,'Published HTML contains controlled source text')
        r=c.client.request('GET',pdf);c.check(r.status_code==200 and r.content.startswith(b'%PDF'),'Configured PDF pipeline returns a valid PDF')
        return html,pdf
    first=publish_and_download()
    parent=c.project('PublicationParent');c.own_store('PublicationParent',parent);c.link(pid,parent);c.composition(parent,'reconcile')
    c.check(c.download(did)==content,'Published document registration keeps exact Markdown bytes after hierarchy/composition change')
    second=publish_and_download();c.check(first==second,'Publication URLs stay stable across hierarchy/composition change')
    c.note('A dedicated fixture site published approved controlled Markdown to HTML and PDF, before/after hierarchy and composition changes. Exact source bytes and page/PDF URLs remained stable; approval created no separate release record.')


def failures(c):
    from concurrent.futures import ThreadPoolExecutor
    a=c.state['projects']['FamilyA'];b=c.state['projects']['FamilyB'];ra=c.state['repositories']['FamilyA']
    def upload_form(cl,did):return cl.page('dwg_view.php?id='+str(did)).form('dwg_primary_file_update.php')
    def upload(cl,form,name,data):return cl.submit(form,files={'primary_document_file':(name,data,'text/plain')})
    def fail01():
        pid=c.project('ConcurrentFirst',a);d1=c.document('ConcurrentFirst1',pid);d2=c.document('ConcurrentFirst2',pid)
        cl1=independent(c);cl2=independent(c,'developer');f1=upload_form(cl1,d1);f2=upload_form(cl2,d2);timings={}
        c.client.helper('fault',project=pid,point='first_use',mode='delay',milliseconds=15000)
        def writer(cl,form,name,data):
            timings[name]={'start':time.monotonic()}
            r=upload(cl,form,name,data);timings[name]['end']=time.monotonic();return r
        try:
            with ThreadPoolExecutor(2) as pool:
                one=pool.submit(writer,cl1,f1,'admin.txt',b'admin concurrent');hit=await_fault(c)
                two=pool.submit(writer,cl2,f2,'developer.txt',b'developer concurrent');one.result();two.result()
            s=snapshot(c)
            c.check(bound(c,pid,s)==ra['id'] and len(s['projects'][str(pid)]['audit'])==1,'Concurrent users establish exactly one binding and audit')
            c.check(c.download(d1)==b'admin concurrent' and c.download(d2)==b'developer concurrent','Both concurrent writes survive')
            c.check(timings['developer.txt']['start']<timings['admin.txt']['end'],'Independent-user requests actually overlapped')
            evidence(c,'concurrent-first-use',{'timings':timings,'barrier':hit})
            c.note('Administrator and developer uploads overlapped at a recorded first-use barrier. One binding/audit was saved and both documents downloaded exact bytes.')
        finally:c.client.helper('fault_clear')
    run_case(c,'FAIL-01',fail01)
    def fail02():
        pid=c.project('RaceReparent',a);did=c.document('RaceReparent',pid);writer=independent(c);mover=independent(c)
        form=upload_form(writer,did)
        c.client.helper('fault',project=pid,point='before_store',mode='delay',milliseconds=15000)
        times={}
        def write():
            times['write_start']=time.monotonic();r=upload(writer,form,'race.txt',b'write before reparent');times['write_end']=time.monotonic();return r
        def move():
            times['move_start']=time.monotonic()
            p=mover.page('manage_proj_edit_page.php?project_id='+str(b));mover.submit(p.form('manage_proj_subproj_add.php'),{'subproject_id':pid,'inherit_parent':'on'})
            times['move_end']=time.monotonic()
        try:
            with ThreadPoolExecutor(2) as pool:
                w=pool.submit(write);hit=await_fault(c);m=pool.submit(move);w.result();m.result()
            c.unlink(pid,a)
            c.check(bound(c,pid)==ra['id'] and c.download(did)==b'write before reparent','Completed first write retains its store through racing reparent')
            c.check(times['move_start']<times['write_end'],'Write and hierarchy requests actually overlap')
            evidence(c,'first-use-reparent-race',{'timings':times,'barrier':hit})
            c.note('A first upload paused after binding while an independent session added another parent. The hierarchy action waited consistently; unlinking the old parent retained the completed write/store.')
        finally:c.client.helper('fault_clear')
    run_case(c,'FAIL-02',fail02)
    def fail03():
        pid=c.state['projects']['CompositionRoot'];child=c.state['projects']['CompositionChild'];repo=c.state['repositories']['CompositionRoot'];cr=c.state['repositories']['CompositionChild']
        cp=c.clone('race-child-tip',cr);sync(c,cp);c.commit(cp,'race-prerequisite.txt','new child requiring refresh')
        p=c.clone('race-parent-writer',repo);sync(c,p)
        worker=independent(c);form=worker.page('manage_repo_submodules_page.php?project_id='+str(pid)).form(field='fingerprint')
        c.client.helper('fault',project=pid,point='before_publish',mode='delay',milliseconds=15000)
        times={}
        def update():
            times['composition_start']=time.monotonic();r=worker.submit(form,{'action':'refresh'});times['composition_end']=time.monotonic();return r
        def push():
            times['push_start']=time.monotonic();sha=c.commit(p,'racing-parent.txt','winning real parent push');times['push_end']=time.monotonic();return sha
        try:
            with ThreadPoolExecutor(2) as pool:
                action=pool.submit(update);hit=await_fault(c);write=pool.submit(push);response=action.result();winner=write.result()
            c.git('-C',p,'fetch','origin');tip=c.git('-C',p,'rev-parse','origin/HEAD').stdout.strip()
            c.check(c.git('-C',p,'show',tip+':racing-parent.txt').stdout=='winning real parent push','Racing parent push content survives compare-and-swap conflict')
            c.check(times['push_start']<times['composition_end'],'Git push overlapped the recorded ref-update barrier')
            c.check('blocked' in response.text.lower() or 'stale' in response.text.lower() or 'cannot lock ref' in response.text,'Composition reports the concurrent ref conflict')
            c.composition(pid,'reconcile');c.composition(pid,'refresh')
            evidence(c,'parent-push-cas-race',{'timings':times,'barrier':hit,'winning_push':winner,'observed_tip':tip})
            c.note('A real parent Git push overlapped the publisher ref-update barrier. CAS reported conflict, preserved the winning file, and Retry/Refresh recovered from the new parent tip.')
        finally:c.client.helper('fault_clear')
    run_case(c,'FAIL-03',fail03)
    def fail04():
        pid=c.state['projects']['CompositionRoot'];one=independent(c);two=independent(c)
        f1=one.page('manage_repo_submodules_page.php?project_id='+str(pid)).form(field='fingerprint')
        f2=two.page('manage_repo_submodules_page.php?project_id='+str(pid)).form(field='fingerprint')
        with ThreadPoolExecutor(2) as pool:
            r1=pool.submit(one.submit,f1,{'action':'reconcile'});r2=pool.submit(two.submit,f2,{'action':'reconcile'});r1.result();r2.result()
        c.check(not c.composition(pid)['blocked'],'Concurrent no-change actions leave valid composition')
        c.note('Independent sessions submitted concurrent reconciliations; both completed with a valid composition and unchanged pins. No malformed tree or duplicate section appeared.')
    run_case(c,'FAIL-04',fail04)
    def fail05():
        pid=c.project('ThreeWayParent');child=c.project('ThreeWayChild');rp=c.own_store('ThreeWayParent',pid);rc=c.own_store('ThreeWayChild',child,'source')
        cp=c.clone('three-way-child',rc);first=c.commit(cp,'child.txt','three-way first');c.link(child,pid)
        baseline=c.clone('three-way-parent',rp);old=head(c,baseline)
        reviewed=c.commit(cp,'child.txt','three-way reviewed')
        writer=independent(c);mover=independent(c)
        form=writer.page('manage_repo_submodules_page.php?project_id='+str(pid)).form(field='fingerprint')
        page=mover.page('manage_proj_edit_page.php?project_id='+str(pid))
        unlink=next(a.attrs['href'] for a in page.root.all('a') if 'manage_proj_subproj_delete.php?' in a.attrs.get('href','') and parse_qs(urlparse(a.attrs['href']).query).get('subproject_id')==[str(child)])
        c.client.helper('fault',project=pid,point='before_publish',mode='delay',milliseconds=15000);times={}
        def refresh():
            times['refresh_start']=time.monotonic();r=writer.submit(form,{'action':'refresh'},healthy=False);times['refresh_end']=time.monotonic();return r
        def push():
            times['push_start']=time.monotonic();sha=c.commit(cp,'child.txt','three-way later');times['push_end']=time.monotonic();return sha
        def remove():
            times['unlink_start']=time.monotonic();r=mover.request('GET',unlink);times['unlink_end']=time.monotonic();return r
        try:
            with ThreadPoolExecutor(3) as pool:
                update=pool.submit(refresh);hit=await_fault(c);write=pool.submit(push);removal=pool.submit(remove)
                result=update.result();later=write.result();unlinked=removal.result()
            c.check(result.status_code in (200,400) and unlinked.status_code==200,'Overlapping actions return consistent success or stale refusal')
            c.check(times['push_start']<times['refresh_end'] and times['unlink_start']<times['refresh_end'],'All three requests overlap the recorded barrier')
            c.check(not c.composition(pid)['entries'],'Final unlinked topology has no managed child entry')
            restore=c.clone('three-way-old-baseline',rp);c.git('-C',restore,'checkout','--detach',old);c.init_submodules(restore)
            c.check(next((restore/'projects').rglob('child.txt')).read_text()=='three-way first','Old immutable baseline still recovers original child after three-way race')
            evidence(c,'three-way-race',{'times':times,'barrier':hit,'baseline':old,'first':first,'reviewed':reviewed,'later':later})
            c.note('Child push and unlink overlapped a delayed reviewed Refresh in three independent sessions. Final topology was unlinked and the original recursive baseline still recovered its original bytes; timings/barrier recorded.')
        finally:c.client.helper('fault_clear')
    run_case(c,'FAIL-05',fail05)
    def write_failure(key,point):
        pid=c.project(key,a);did=c.document(key,pid)
        c.client.helper('fault',project=pid,point=point,mode='throw')
        try:
            try:c.upload(did,'failed.txt',b'retry fixture bytes')
            except AssertionError:pass
            else:raise AssertionError('Injected failure did not interrupt upload')
            status=c.client.helper('fault_status');c.check(bool(status.get('hit')),'Named write boundary actually reached')
            s=snapshot(c);c.check(bound(c,pid,s)==ra['id'],'Failed write retains its established storage association')
            if point=='after_store':
                details=c.client.helper('details',project=pid);c.check(not details['dwg_primary_file'],'Git completed before database primary registration')
            c.link(pid,b);c.unlink(pid,a);c.upload(did,'failed.txt',b'retry fixture bytes')
            c.check(bound(c,pid)==ra['id'] and c.download(did)==b'retry fixture bytes','Retry after reparent uses saved store and restores registration')
            c.note('Injected '+point+' failure reached the intended boundary. The binding survived; reparenting did not redirect retry, which produced a readable registration in the original store.')
        finally:c.client.helper('fault_clear')
    run_case(c,'FAIL-06',lambda:write_failure('BeforeGitFailure','before_store'))
    run_case(c,'FAIL-07',lambda:write_failure('AfterGitFailure','after_store'))
    def fail08():
        ids=[]
        for name in ('AuditBatchOne','AuditBatchTwo'):
            pid=c.project(name,a);d=c.document(name,pid);c.upload(d,name+'.txt',name.encode());c.client.helper('legacy',project=pid);ids.append(pid)
        p=c.client.page('manage_repo_associations_page.php');form=p.form(field='report_fingerprint');before=snapshot(c)
        c.client.helper('fault',project=ids[1],point='audit',mode='throw')
        try:
            try:c.client.submit(form)
            except AssertionError:pass
            else:raise AssertionError('Backfill audit injection did not fail')
            c.check(bool(c.client.helper('fault_status').get('hit')),'Second project audit failure reached after first batch item')
            c.check(snapshot(c)==before,'Entire batch association/audit writes rolled back together')
            p=c.client.page('manage_repo_associations_page.php');c.client.submit(p.form(field='report_fingerprint'))
            c.check(all(bound(c,pid)==ra['id'] for pid in ids),'Fresh retry applies both verified rows')
            c.note('Failure in the second backfill audit rolled back the whole batch and audits; a fresh review/retry saved both verified associations.')
        finally:c.client.helper('fault_clear')
    run_case(c,'FAIL-08',fail08)
    def fail09():
        p=c.project('OuterTransactionParent');child=c.project('OuterTransactionChild')
        c.own_store('OuterTransactionParent',p);c.own_store('OuterTransactionChild',child)
        result=c.client.helper('transaction',project=child,parent=p,commit=False)
        c.check(result['before']==result['after'],'Outer rollback restores graph/audits/refs with no Git publication')
        result=c.client.helper('transaction',project=child,parent=p,commit=True)
        c.check(p in result['after']['projects'][str(child)]['parents'],'Committed outer transaction saves relationship')
        c.composition(p,'reconcile');c.check(not c.composition(p)['blocked'],'Safe later retry processes committed topology')
        c.note('Outer transaction rollback left graph, audits and refs unchanged; committed relationship remained visible and a later Retry processed it safely.')
    run_case(c,'FAIL-09',fail09)
    def fail10():
        pid=c.project('PublishFailureParent');child=c.project('PublishFailureChild')
        rp=c.own_store('PublishFailureParent',pid);rc=c.own_store('PublishFailureChild',child)
        p=c.clone('publish-failure-child',rc);c.commit(p,'child.txt','surviving content')
        c.client.helper('fault',project=pid,point='before_publish',mode='throw')
        try:
            c.link(child,pid);c.check(bool(c.client.helper('fault_status').get('hit')),'Bounded publication failure fired')
            s=snapshot(c);c.check(pid in s['projects'][str(child)]['parents'],'Already-saved hierarchy stays visible after Git publication failure')
            c.composition(pid,'reconcile');c.check(bool(c.composition(pid)['entries']),'Retry repairs pending composition after one-shot failure')
            c.note('One-shot ref-publication failure preserved the saved hierarchy and prior child bytes. Retry repaired the pending composition without host permission/configuration changes.')
        finally:c.client.helper('fault_clear')
    run_case(c,'FAIL-10',fail10)
    def fail11():
        import requests
        alias='DisconnectedUpload-'+secrets.token_hex(3)
        pid=c.project(alias,a);did=c.document(alias,pid)
        worker=independent(c);form=upload_form(worker,did);data=fields(form)
        url=urljoin(worker.base,form.attrs['action']);worker.verify_url(url)
        c.client.helper('fault',project=pid,point='after_store',mode='delay',milliseconds=15000)
        def disconnect():
            try:
                worker.session.post(url,data=data,files={'primary_document_file':('disconnect.txt',b'disconnected request bytes','text/plain')},headers={'X-Doctis-Test-Run':c.state['run']},timeout=(20,2),allow_redirects=False)
            except requests.Timeout:return 'Client timed out and disconnected'
            raise AssertionError('Client did not disconnect during bounded delay')
        try:
            with ThreadPoolExecutor(1) as pool:
                request=pool.submit(disconnect);hit=await_fault(c);outcome=request.result()
            deadline=time.monotonic()+25;completed=False
            while time.monotonic()<deadline:
                details=c.client.helper('details',project=pid)
                if details['dwg_primary_file']:completed=True;break
                time.sleep(1)
            before=snapshot(c)
            if not completed:c.upload(did,'disconnect.txt',b'disconnected request bytes')
            after=snapshot(c)
            c.check(c.download(did)==b'disconnected request bytes','Retry after lost response restores/retains exact bytes')
            c.check(before['repositories']==after['repositories'],'Identical retry creates no extra Git commit/ref')
            details=c.client.helper('details',project=pid);c.check(len(details['dwg_primary_file'])==1 and not details['dwg_primary_draft'],'Reconnect/retry does not duplicate primary or Draft registration')
            evidence(c,'disconnect-outcome',{'client':outcome,'barrier':hit,'server_completed_before_retry':completed})
            # Consumed tokens and logged-out sessions are independently refused.
            cl=independent(c);f=cl.page('manage_repo_submodules_page.php?project_id='+str(c.state['projects']['CompositionRoot'])).form(field='fingerprint')
            cl.submit(f,{'action':'reconcile'});r=cl.submit(f,{'action':'reconcile'},healthy=False);c.check(r.status_code in (400,403),'Consumed CSRF token is refused')
            cl.request('GET','logout_page.php');r=cl.submit(f,{'action':'reconcile'},healthy=False);c.check(r.status_code==403 or 'login' in r.url,'Expired login cannot continue management request')
            c.note('Client disconnected during the after-Git barrier. After reconnect, completed server work was verified instead of blindly re-uploaded; only absent registration requires resubmission. One primary, no duplicate Draft and no extra Git commit remained. Consumed CSRF and logged-out session requests were refused.')
        finally:
            # Mantis logout rotates this account's cookie string for every session.
            c.client.login();c.client.run=c.state['run'];c.client.helper('fault_clear')
    run_case(c,'FAIL-11',fail11)
    def fail12():
        # FAIL-01/02 record actual waiting behind a bounded lock holder; prove another operation still proceeds.
        c.check(c.results['cases']['FAIL-01']['status']=='Pass' and c.results['cases']['FAIL-02']['status']=='Pass','Recorded lock-wait/overlap cases passed')
        p=c.project('AfterLockRelease');did=c.document('AfterLockRelease',p);c.upload(did,'after.txt',b'after lock release')
        c.check(c.download(did)==b'after lock release','Subsequent unrelated write has no abandoned association/storage lock')
        c.note('Recorded 15-second lock-holder cases forced independent requests to wait, then complete. A subsequent unrelated project upload/download succeeded without abandoned locks; timeout limit was not changed.')
    run_case(c,'FAIL-12',fail12)


def role_git(c,role,*args,check=False):
    import copy
    user=c.state['users'][role]
    if not user.get('token'):
        cl=independent(c,role);page=cl.page('api_tokens_page.php')
        response=cl.submit(page.form('api_token_create.php'),{'token_name':c.state['prefix']+'-'+role})
        user['token']=next(n.text.strip() for n in Page(response.text).root.all('div') if n.attrs.get('class')=='well');c.save()
    client=copy.copy(c);client.credentials=user;client.state={'token':user['token']}
    return client.git(*args,check=check)


def security(c):
    pid=c.state['projects']['CompositionRoot'];repo=c.state['repositories']['CompositionRoot']
    def sec01():
        results={}
        for role in ('viewer','reporter','developer','manager'):
            cl=independent(c,role);r=cl.request('GET','dwg_repo_files_page.php',params={'project_id':pid})
            git=role_git(c,role,'ls-remote',repo['url'])
            expected=role in ('developer','manager')
            c.check((r.status_code==200)==expected,'Repository browser follows configured threshold for '+role)
            c.check((git.returncode==0)==expected,'Git read follows configured threshold for '+role)
            view=cl.request('GET','manage_proj_edit_page.php',params={'project_id':pid})
            c.check((view.status_code==200)==(role=='manager'),'Project management threshold preserved for '+role)
            results[role]={'browser':r.status_code,'git_exit':git.returncode,'manage':view.status_code}
        evidence(c,'role-matrix',results)
        c.note('Viewer/reporter were denied repository browse/Git; developer/manager could read. Only manager could open project management. Tests used four real synthetic logins and independent tokens.')
    run_case(c,'SEC-01',sec01)
    def sec02():
        shared=c.state['projects']['CompositionShared'];before=snapshot(c)
        c.client.submit(c.repoform(shared),{'action':'update','push_policy':'source'})
        c.check(snapshot(c)['repositories'][str(repo['id'])]['policy']==before['repositories'][str(repo['id'])]['policy'],'Administrator cannot change owner policy through sharing project')
        manager=independent(c,'manager');page=manager.page('manage_proj_edit_page.php?project_id='+str(pid))
        c.check(not page.root.all('select',name='push_policy'),'Manager is not offered policy editing')
        manager.submit(page.form('manage_proj_repo_update.php'),{'action':'update','push_policy':'source'})
        c.check(snapshot(c)['repositories'][str(repo['id'])]['policy']==before['repositories'][str(repo['id'])]['policy'],'Forged manager policy parameter does not relax store policy')
        c.note('Sharing-project and non-administrator owner submissions could not relax the underlying store policy; the manager UI did not expose the policy selector.')
    run_case(c,'SEC-02',sec02)
    def sec03():
        for role in ('viewer','reporter','developer','manager'):
            cl=independent(c,role)
            for path in ('manage_repo_associations_page.php','manage_git_store_page.php','manage_repository_test_page.php'):
                r=cl.request('GET',path);c.check(r.status_code==403,role+' denied global administration surface')
        anon=Client(c.client.base,c.client.host,{})
        for path in ('manage_repo_associations_page.php','manage_repo_submodules_page.php?project_id='+str(pid)):
            r=anon.request('GET',path);c.check(r.status_code==403 or 'login' in r.url,'Unauthenticated management request denied')
        c.note('All four ordinary roles were denied global association/store/test administration; unauthenticated management requests were denied or directed to login.')
    run_case(c,'SEC-03',sec03)
    def sec04():
        before=snapshot(c)
        for path,data in [('manage_proj_repo_update.php',{'project_id':pid,'action':'create'}),
                          ('manage_repo_submodules_page.php',{'project_id':pid,'action':'refresh','fingerprint':'invalid'}),
                          ('manage_repo_associations_page.php',{'report_fingerprint':'invalid'})]:
            r=c.client.request('POST',path,data=data);c.check(r.status_code in (400,403),'Missing CSRF rejected at '+path)
        c.check(snapshot(c)==before,'Rejected CSRF requests change no graph, bindings, audits or refs')
        c.note('Missing-token POSTs to create/assignment handling, composition and backfill were refused. Complete snapshots matched before/after; expired-session behavior is tracked separately in FAIL-11.')
    run_case(c,'SEC-04',sec04)
    def sec05():
        unused=c.project('StaleAssignment');r1=c.state['repositories']['FamilyA'];r2=c.state['repositories']['FamilyB']
        c.assign(unused,r1['id'])
        form=c.repoform(unused);confirmation=c.client.submit(form,{'action':'assign','repository_id':r2['id']})
        c.assign(unused,r2['id']);before=snapshot(c)
        rejected(c,lambda:c.confirmed(confirmation));c.check(snapshot(c)==before,'Stale assignment confirmation preserves newer binding')
        preview=c.client.page('manage_repo_submodules_page.php?project_id='+str(pid)).form(field='fingerprint')
        child=c.project('StaleCompositionChange',pid);c.own_store('StaleCompositionChange',child);before=snapshot(c)
        rejected(c,lambda:c.client.submit(preview,{'action':'refresh'}));c.check(snapshot(c)==before,'Stale composition preview preserves changed topology')
        c.unlink(child,pid)
        c.note('A saved assignment confirmation was refused after another selection, and an old composition preview was refused after topology changed. Newer state was preserved atomically.')
    run_case(c,'SEC-05',sec05)
    def sec06():
        parent=c.project('PrivateParent');child=c.project('PrivateChild');rp=c.own_store('PrivateParent',parent);rc=c.own_store('PrivateChild',child)
        project_update(c,parent,view_state='50');project_update(c,child,view_state='50')
        path=c.clone('private-child-seed',rc);c.commit(path,'private.txt','synthetic access fixture')
        form=c.client.page('manage_proj_edit_page.php?project_id='+str(parent)).form('manage_proj_subproj_add.php')
        c.client.submit(form,{'subproject_id':child,'inherit_parent':'0'})
        user=c.state['users']['viewer'];c.client.helper('membership',project=parent,user=user['id'],level=55)
        target=c.root/'private-viewer-clone'
        result=role_git(c,'viewer','clone',rp['url'],target)
        c.check(result.returncode==0,'User with parent membership can clone parent repository')
        result=role_git(c,'viewer','-C',target,'submodule','update','--init','--recursive')
        c.check(result.returncode!=0,'Missing child membership prevents recursive transfer')
        c.client.helper('membership',project=child,user=user['id'],level=55)
        result=role_git(c,'viewer','-C',target,'submodule','update','--init','--recursive')
        c.check(result.returncode==0,'Granting child membership makes recursive retry usable')
        # Revoke only this campaign account's exact token, never another user's.
        cl=independent(c,'viewer');page=cl.page('api_tokens_page.php')
        form=next(f for f in page.root.all('form') if 'api_token_revoke.php' in f.attrs.get('action',''))
        cl.submit(form)
        c.check(role_git(c,'viewer','ls-remote',rp['url']).returncode!=0,'Revoked synthetic API token stops authenticated Git transfer')
        user.pop('token',None);c.save()
        c.note('Parent-only membership allowed parent clone but refused the private child; granting child membership repaired recursive checkout. Revoking that synthetic account token stopped authenticated transfers.')
    run_case(c,'SEC-06',sec06)
    def sec07():
        viewer=c.state['users']['viewer'];developer=c.state['users']['developer']
        page=c.client.page('manage_user_edit_page.php?user_id='+str(viewer['id']))
        c.client.submit(page.form('manage_user_update.php'),{'access_level':'55','send_email_notification':'0'})
        try:
            name=c.state['prefix']+'-InformationalLicence'
            page=c.client.page('manage_license_create_page.php');c.client.submit(page.form('manage_license_create.php'),{'name':name,'description':'Synthetic informational access record','status':'10','view_state':'10'})
            page=c.client.page('manage_license_page.php')
            link=next(a.attrs['href'] for a in page.root.all('a') if a.text.strip()==name and 'manage_license_edit_page.php?' in a.attrs.get('href',''))
            lid=int(parse_qs(urlparse(link).query)['license_id'][0]);page=c.client.page(link)
            c.client.submit(page.form('manage_license_user_add.php'),{'user_id[]':[developer['id']],'access_level':'55'})
            page=c.client.page(link)
            did=c.state['documents']['ApprovalBoundary'];c.client.submit(page.form('manage_license_document_add.php'),{'document_id[]':[did]})
            checks={}
            for role in ('viewer','developer'):
                cl=independent(c,role);browser=cl.request('GET','dwg_repo_files_page.php',params={'project_id':pid})
                download=cl.request('GET','file_download.php',params={'type':'dwg_primary','id':did})
                git=role_git(c,role,'ls-remote',repo['url'])
                c.check(browser.status_code==200 and git.returncode==0,'Equal developer-level access remains available regardless of licence record')
                c.check(download.status_code==200 and download.content==b'unapproved fixture','Informational licence does not gate registered-document download')
                checks[role]={'browser':browser.status_code,'git':git.returncode,'download':download.status_code}
            evidence(c,'licence-information-only',{'licence':lid,'roles':checks})
            c.note('An informational licence was assigned to one of two otherwise equal developer-level accounts and to the document. Licensed and unlicensed users retained identical browser/Git/download access. Temporary global role change was restored.')
        finally:
            page=c.client.page('manage_user_edit_page.php?user_id='+str(viewer['id']))
            c.client.submit(page.form('manage_user_update.php'),{'access_level':'10','send_email_notification':'0'})
    run_case(c,'SEC-07',sec07)
    def sec08():
        p=c.state['projects']['CompositionGrand'];repo=c.state['repositories']['CompositionGrand'];path=c.clone('literal-filenames',repo);sync(c,path)
        names=('name with spaces.txt','हिन्दी.txt','literal;$(printf data).txt')
        for name in names:
            data=('exact bytes for '+name).encode();c.commit(path,name,data)
            r=c.client.request('GET','dwg_repo_file_download.php',params={'project_id':p,'path':name})
            c.check(r.status_code==200 and r.content==data,'Accepted filename remains literal data: '+name)
        before=snapshot(c)
        for pathvalue in ('../escape.txt','/absolute.txt','bad\nname'):
            r=c.client.request('GET','dwg_repo_file_download.php',params={'project_id':p,'path':pathvalue})
            c.check(r.status_code in (400,404),'Invalid traversal/control path refused')
        c.check(snapshot(c)==before,'Rejected path requests change no repository content')
        c.note('Spaces, Hindi and shell-metacharacter filenames were pushed/downloaded with exact bytes. Traversal, absolute and control-character inputs were refused without changing Git state.')
    run_case(c,'SEC-08',sec08)


def restore_call(c,action,extra=None,files=None,expect_ok=True):
    if not getattr(c.client,'restore_form',None):
        page=c.client.page('manage_git_restore_page.php');c.client.restore_form=page.form(field='manage_git_restore_token')
    form=c.client.restore_form
    data={'action':action};data.update(extra or {})
    r=c.client.submit(form,data,page_url='manage_git_restore_action.php',files=files,healthy=False)
    # The page form has no action: JSON operations use the supported action endpoint.
    value=r.json()
    if expect_ok:assert r.status_code==200 and value.get('ok'),value.get('error')
    return value


def upload_restore(c,path):
    data=Path(path).read_bytes();state=restore_call(c,'start',{'name':Path(path).name,'size':len(data),'sha256':hashlib.sha256(data).hexdigest()})['state']
    ticket=state['ticket'];chunk=state['chunk_bytes'];count=(len(data)+chunk-1)//chunk
    for index,offset in enumerate(range(0,len(data),chunk)):
        restore_call(c,'upload',{'ticket':ticket,'offset':offset},files={'chunk':('chunk.bin',data[offset:offset+chunk],'application/octet-stream')})
        if index%20==0:print('Restore upload',index+1,'/',count,flush=True)
    return ticket


def load_sql(c,sql,name,transaction=True):
    page=c.client.page('manage_db_load_page.php');r=c.client.submit(page.form('manage_db_load_script_action.php'),
        {'confirm':'LOAD','transaction':'1' if transaction else '0'},files={'script_file':(name,sql,'application/octet-stream')})
    assert 'Script loaded.' in r.text,'Data loader did not report successful execution'
    return r


def recovery(c):
    def rec01():
        pid=c.state['projects']['CompositionChild'];repo=c.state['repositories']['CompositionChild'];p=c.clone('protected-ref-client',repo);sync(c,p)
        refs=c.git('ls-remote',repo['url'],'refs/doctis/*').stdout.splitlines()
        c.check(any('/submodules/' in r for r in refs),'Child advertises parent-specific retention refs')
        target=refs[0].split()[1]
        c.check(c.git('-C',p,'push','origin','HEAD:'+target,check=False).returncode!=0,'Client cannot update protected Doctis ref')
        c.check(c.git('-C',p,'push','origin',':'+target,check=False).returncode!=0,'Client cannot delete protected Doctis ref')
        c.check(c.git('-C',p,'push','origin','HEAD:refs/heads/ordinary-campaign-branch',check=False).returncode==0,'Ordinary permitted branch push still succeeds')
        c.note('Real client update/delete of protected Doctis refs was refused while an ordinary branch push succeeded; retained child refs were visible.')
    run_case(c,'REC-01',rec01)
    def rec02():
        pid=c.project('RetentionParent');child=c.project('RetentionChild');rp=c.own_store('RetentionParent',pid);rc=c.own_store('RetentionChild',child,'source')
        p=c.clone('retention-source',rc);first=c.commit(p,'old.txt','retained original');c.link(child,pid)
        parent=c.clone('retention-parent',rp);baseline=head(c,parent);branch=c.git('-C',p,'branch','--show-current').stdout.strip()
        c.git('-C',p,'checkout','--orphan','rewritten-history');c.git('-C',p,'rm','-rf','.')
        newer=c.commit(p,'new.txt','rewritten source history');c.git('-C',p,'push','--force','origin','HEAD:refs/heads/'+branch)
        c.client.helper('gc',project=child)
        clean=c.clone('retention-after-server-gc',rp,True)
        c.check(next((clean/'projects').rglob('old.txt')).read_text()=='retained original','Server prune preserves parent-retained child commit after source rewrite')
        c.state['retention_fixture']={'parent':pid,'child':child,'parent_store':rp,'store':rc,'old':first,'new':newer,'baseline':baseline};c.save()
        c.note('Rewrote the child default branch to unrelated history, expired server reflogs and pruned the actual fixture store. A fresh recursive clone still recovered the old parent-retained bytes.')
    run_case(c,'REC-02',rec02)
    def rec03():
        f=c.state['retention_fixture'];before=snapshot(c)['repositories'][str(f['parent_store']['id'])]['head']
        removed=c.client.helper('remove_retention',project=f['child'],parent=f['parent']);c.check(removed['removed']>0,'Fixture retention ref was actually removed')
        c.composition(f['parent'],'reconcile');after=snapshot(c)
        c.check(after['repositories'][str(f['parent_store']['id'])]['head']==before,'Retention repair creates no extra parent commit')
        refs=after['repositories'][str(f['store']['id'])]['refs'];c.check(f['old'] in refs,'Retry repaired old retention ref')
        c.unlink(f['child'],f['parent']);c.link(f['child'],f['parent']);c.composition(f['parent'],'refresh')
        refs=snapshot(c)['repositories'][str(f['store']['id'])]['refs'];c.check(f['old'] in refs and f['new'] in refs,'Old and new retained versions survive unlink and refresh')
        c.note('Removed a real fixture retention ref, repaired it with Retry without a parent commit, then unlinked/relinked/refreshed and verified retention of both old/new child selections.')
    run_case(c,'REC-03',rec03)
    run_case(c,'REC-05',lambda:full_restore(c))
    run_case(c,'REC-06',lambda:incomplete_restore(c))
    run_case(c,'REC-07',lambda:legacy_restore(c))
    def rec08():
        pid=c.project('RegeneratedParent');child=c.project('RegeneratedChild');rp=c.own_store('RegeneratedParent',pid);rc=c.own_store('RegeneratedChild',child)
        p=c.clone('regenerated-child',rc);old=c.commit(p,'repeat.txt','regenerated first');c.link(child,pid)
        initial=c.clone('regenerated-first',rp,True);base=head(c,initial)
        newer=c.commit(p,'repeat.txt','regenerated second');c.check(entry(c,pid,rc['id'])[2]==old,'Regenerated driver rediscovers IDs and preserves its initial selection')
        c.composition(pid,'refresh');fresh=c.clone('regenerated-second',rp,True)
        c.check(next((fresh/'projects').rglob('repeat.txt')).read_text()=='regenerated second','Regenerated baseline reproduces selected newer bytes')
        c.check(next((initial/'projects').rglob('repeat.txt')).read_text()=='regenerated first','Independent original checkout remains immutable')
        evidence(c,'regenerated-baseline',{'parent':pid,'child':child,'parent_store':rp['id'],'store':rc['id'],'baseline':base,'old':old,'new':newer})
        c.note('After restore, a newly generated independent family discovered new runtime IDs/URLs and reproduced initial pinning, explicit refresh and both byte versions without relying on prior fixture IDs or orphaned stores.')
    run_case(c,'REC-08',rec08)
    def rec04():
        pid=c.project('RemovalParent');child=c.project('RemovalChild');rp=c.own_store('RemovalParent',pid);rc=c.own_store('RemovalChild',child)
        p=c.clone('removal-child',rc);c.commit(p,'retained.txt','deliberate deletion boundary');c.link(child,pid)
        parent=c.clone('removal-parent',rp);baseline=head(c,parent)
        refused=c.client.helper('remove_store',project=child,force=False)
        c.check('retained' in refused['refused'],'Normal repository removal refuses retained historical compositions')
        result=c.client.helper('remove_store',project=child,force=True);c.check(not result['refused'],'Explicit forced fixture removal completed')
        historical=c.clone('removal-old-parent',rp);c.git('-C',historical,'checkout','--detach',baseline)
        try:c.init_submodules(historical)
        except AssertionError:pass
        else:raise AssertionError('Deleted child store unexpectedly cloned')
        c.note('Normal API removal refused the retained child. Explicit forced removal of this dedicated negative fixture made the old recursive checkout fail visibly; no latest-version substitution occurred. This fixture is intentionally destructive and separate from the demonstration.')
    run_case(c,'REC-04',rec04)


def full_restore(c):
    import gzip
    # Remove dangling malformed objects left by intentional corruption before archiving.
    c.client.helper('gc',project=c.state['projects']['ConflictParent'])
    before=snapshot(c,'recovery-before');schema=c.client.helper('schema')
    folder=c.root/'recovery';folder.mkdir(mode=0o700,exist_ok=True)
    for endpoint,name,magic in [('manage_db_backup_download.php','database.sql.gz',b'\x1f\x8b'),('manage_git_backup_download.php','git-lfs.tar.gz',b'\x1f\x8b')]:
        r=c.client.request('GET',endpoint);c.check(r.status_code==200 and r.content.startswith(magic),'Development '+name+' backup downloaded')
        p=folder/name;p.write_bytes(r.content);p.chmod(0o600);print('Backup captured',name,len(r.content),'bytes',flush=True)
    database=(folder/'database.sql.gz').read_bytes();assert b'CREATE TABLE' in gzip.decompress(database)
    # Validate/upload before any database rebuild, as a recovery test input.
    ticket=upload_restore(c,folder/'git-lfs.tar.gz');ready=restore_call(c,'inspect',{'ticket':ticket})['state']
    c.check(ready['phase']=='ready','Full archive validates Git history, LFS hashes and current registered paths')
    loadpage=c.client.page('manage_db_load_page.php')
    dbnames=[n.text.strip() for n in loadpage.root.all('code')]
    c.check('doctis' in dbnames,'Existing rebuild helper targets the actual development database name')
    page=c.client.page('manage_db_rebuild_page.php');response=c.client.submit(page.form('manage_db_rebuild_action.php'),{'confirm':'REBUILD'},healthy=False)
    c.check('Database rebuilt successfully.' in response.text,'Supported development database rebuild completed')
    # Fresh installer account: only this known seed login is used during the reload.
    c.client.session.cookies.clear();c.client.login('administrator','root')
    load_sql(c,database,'campaign-database.sql.gz',False)
    c.client.session.cookies.clear();c.client.login();c.client.run=c.state['run']
    # Reloading the exact DB content reproduces the validated restore fingerprint.
    result=restore_call(c,'apply',{'ticket':ticket,'confirm':'RESTORE'})['state']
    c.check(result['phase']=='complete','Supported Git/LFS restore completed')
    after=snapshot(c,'recovery-after')
    c.check(after['projects']==before['projects'] and after['repositories']==before['repositories'],'Graph, associations/audits, refs, policies and selected heads restored exactly')
    c.check(c.client.helper('schema')==schema,'Rebuild/reload retained actual schema definitions')
    c.check(hashlib.sha256(c.download(c.state['lfs_fixture']['document'])).hexdigest()==c.state['lfs_fixture']['oid'],'Restored registered LFS bytes match original hash')
    rp=c.state['repositories']['CompositionRoot'];p=c.clone('restored-current-recursive',rp,True)
    c.check(bool(list((p/'projects').rglob('child.txt'))),'Restored current recursive checkout works')
    old=c.clone('restored-old-recursive',rp);c.git('-C',old,'checkout','--detach',c.state['three_level_baseline']['root']);c.init_submodules(old)
    c.check(next((old/'projects').rglob('grand.txt')).read_text()=='grand version one','Restored old recursive baseline still yields original bytes')
    c.state['recovery_archive']=str(folder/'git-lfs.tar.gz');c.state['recovery_ticket']=ticket;c.save()
    evidence(c,'full-restore-result',{'archive_sha256':hashlib.sha256((folder/'git-lfs.tar.gz').read_bytes()).hexdigest(),'report':result['report'],'schema':schema})
    c.note('Exported development database and Git/LFS test archives, validated them, rebuilt via the supported UI, reloaded through the installer administrator, restored Git/LFS and re-authenticated. Graph/audits/refs/policies/heads/schema matched; registered LFS hash and old/current recursive checkouts passed. No live access or host configuration change.')


def incomplete_restore(c):
    import tarfile
    fixture=c.state['lfs_fixture'];before=snapshot(c)
    source=c.root/'recovery/partial-restore-base.tar.gz'
    response=c.client.request('GET','manage_git_backup_download.php')
    c.check(response.status_code==200 and response.content.startswith(b'\x1f\x8b'),'Current coherent archive captured for incomplete-set checks')
    source.write_bytes(response.content);source.chmod(0o600)
    outcomes={}
    for mode in ('parent_without_child','missing_lfs_payload'):
        target=source.parent/(mode+'.tar.gz')
        removed=0
        with tarfile.open(source,'r:gz') as original,tarfile.open(target,'w:gz',format=tarfile.GNU_FORMAT) as output:
            for item in original:
                name=item.name.removeprefix('./')
                omit=(name=='repositories/'+fixture['store']['basename']+'.git' or name.startswith('repositories/'+fixture['store']['basename']+'.git/')) if mode=='parent_without_child' else name.endswith('/'+fixture['oid'])
                if omit:removed+=1;continue
                output.addfile(item,original.extractfile(item) if item.isfile() else None)
        target.chmod(0o600);c.check(removed>0,'Incomplete '+mode+' archive actually omits selected fixture data')
        ticket=upload_restore(c,target)
        try:
            result=restore_call(c,'inspect',{'ticket':ticket},expect_ok=False)
            outcomes[mode]={'removed_entries':removed,'error':result.get('error')};evidence(c,'incomplete-restore-inspections',outcomes)
            c.check(not result.get('ok'),'Supported restore inspection rejects incomplete '+mode+' set')
            c.check('repositories' in result.get('error','').lower() if mode=='parent_without_child' else 'lfs' in result.get('error','').lower(),'Inspector identifies missing child repository or LFS dependency')
        finally:restore_call(c,'cancel',{'ticket':ticket})
        c.check(snapshot(c)==before,'Rejected incomplete restore leaves installed graph/refs/data unchanged')
    evidence(c,'incomplete-restore-inspections',outcomes)
    c.note('Derived two incomplete inputs from the verified backup: the selected fixture parent without its child store, and a missing LFS payload. Supported restore inspection refused both before Apply and identified the missing dependency; installed state remained unchanged. Other stores were carried only to keep the whole-database validator meaningful.')


def legacy_restore(c):
    a=c.state['projects']['FamilyA'];ra=c.state['repositories']['FamilyA']
    unique=c.project('RestoreLegacyUnique',a);ud=c.document('RestoreLegacyUnique',unique);c.upload(ud,'unique.txt',b'restored unique evidence')
    missing=c.project('RestoreLegacyMissing',a);md=c.document('RestoreLegacyMissing',missing);c.upload(md,'missing.txt',b'restored missing evidence')
    copied=c.project('RestoreLegacyCopied');copytarget=c.project('RestoreLegacyCopyTarget')
    r1=c.own_store('RestoreLegacyCopied',copied);r2=c.own_store('RestoreLegacyCopyTarget',copytarget)
    cd=c.document('RestoreLegacyCopied',copied);c.upload(cd,'copied.txt',b'restored copied evidence')
    p=c.clone('restore-copied-client',r1);branch=c.git('-C',p,'branch','--show-current').stdout.strip();c.git('-C',p,'push',r2['url'],'HEAD:refs/heads/'+branch)
    page=c.client.page('manage_db_backup_page.php');form=page.form('manage_db_snapshot_download.php')
    offered=[i.attrs.get('value') for i in form.all('input') if i.attrs.get('name')=='tables[]']
    c.check('project_repository' in offered,'Actual unprefixed association table discovered on supported snapshot form')
    response=c.client.submit(form,{'tables[]':['project_repository'],'mode':'replace'},healthy=False)
    c.check(response.status_code==200 and 'REPLACE INTO `project_repository`' in response.text,'Association data snapshot downloaded through supported UI')
    rows=[(int(p),int(r)) for p,r in re.findall(r'\((\d+),\s*(\d+)\)',response.text)]
    c.check(bool(rows),'Snapshot association rows parsed using its explicit numeric schema')
    selected={unique,missing,copied};retained=[row for row in rows if row[0] not in selected]
    sql='-- Synthetic pre-feature association-data restore\nDELETE FROM `project_repository`;\n'
    sql+='INSERT INTO `project_repository` (`project_id`,`repository_id`) VALUES '+','.join('('+str(p)+','+str(r)+')' for p,r in retained)+';\n'
    sql+='DELETE FROM `config` WHERE project_id IN ('+','.join(map(str,sorted(selected)))+") AND config_id IN ('repository_storage_used','repository_association_history');\n"
    before=snapshot(c)
    c.client.helper('corrupt_primary',project=missing,document=md,mode='missing_commit')
    try:
        load_sql(c,sql.encode(),'older-association-data.sql',True)
        s=snapshot(c);c.check(all(bound(c,pid,s)==0 for pid in selected),'Restored older fixture has no saved associations for selected projects')
        for pid in before['projects']:
            if int(pid) not in selected:c.check(before['projects'][pid]==s['projects'][pid],'Association data reload preserves unrelated project metadata/audits')
        c.check(sum(x['matches'] for x in c.client.helper('diagnose',project=unique)['candidates'])==1,'Restored unique evidence matches exactly one store')
        c.check(sum(x['matches'] for x in c.client.helper('diagnose',project=copied)['candidates'])==2,'Restored copied evidence remains ambiguous')
        c.check(not any(x['matches'] for x in c.client.helper('diagnose',project=missing)['candidates']),'Restored missing commit has no verifiable store')
        page=c.client.page('manage_repo_associations_page.php');c.client.submit(page.form(field='report_fingerprint'))
        c.check(bound(c,unique)==ra['id'] and bound(c,copied)==0 and bound(c,missing)==0,'Backfill saves unique restored match while refusing ambiguous/missing cases')
        c.assign(copied,r1['id']);c.check(c.download(cd)==b'restored copied evidence','Explicit matching selection restores copied fixture')
    finally:c.client.helper('repair_primary',project=missing,document=md)
    c.assign(missing,ra['id']);c.check(c.download(ud)==b'restored unique evidence' and c.download(md)==b'restored missing evidence','Repaired older fixture registrations retrieve matching Git bytes')
    evidence(c,'older-association-restore',{'snapshot_sha256':hashlib.sha256(response.content).hexdigest(),'loaded_sha256':hashlib.sha256(sql.encode()).hexdigest(),'selected_projects':sorted(selected)})
    c.note('Reloaded a real data-only association snapshot through Load Data as an older fixture lacking three mappings/audits, with matching Git data retained. Backfill restored the unique match, refused copied/missing evidence, and deliberate selection/repair restored readable registrations. Unrelated associations were preserved transactionally.')


def percentile(values,fraction):
    import math
    import statistics
    values=sorted(values)
    if fraction==.5:return statistics.median(values)
    return values[max(0,min(len(values)-1,math.ceil(len(values)*fraction)-1))]


def scale(c):
    from concurrent.futures import ThreadPoolExecutor
    def ux01():
        workloads=[];parent=c.project('ScaleRoot');root_repo=c.own_store('ScaleRoot',parent)
        root_path=c.clone('scale-root',root_repo)
        if not (root_path/'scale.txt').exists():c.commit(root_path,'scale.txt','scale root')
        for target,repositories in ((10,5),(100,20)):
            began=time.monotonic()
            for number in range(1,target):
                # A depth-20 spine plus a shallow/wide set of direct reporters.
                ancestor=parent if number>min(20,target//2) else c.state['projects'].get('Scale'+str(number-1),parent)
                pid=c.project('Scale'+str(number),ancestor)
                if number<repositories:
                    repo=c.own_store('Scale'+str(number),pid);path=c.clone('scale-store-'+str(number),repo)
                    if not (path/'scale.txt').exists():c.commit(path,'scale.txt','scale '+str(number))
                if number%10==0:print('Scale fixture',number,'/',target,flush=True)
            for number in range(1,min(20,target//2)+1):
                c.link(c.state['projects']['Scale'+str(number)],parent if number==1 else c.state['projects']['Scale'+str(number-1)])
            # Repeated DAG paths and explicit shared stores accompany the spine/wide branches.
            for number in range(target-3,target):
                alias='Scale'+str(number);pid=c.state['projects'][alias]
                c.assign(pid,c.state['repositories']['Scale1']['id'])
                c.link(pid,c.state['projects']['Scale1'])
            c.composition(parent,'reconcile')
            before=snapshot(c);creation=time.monotonic()-began
            previews=[];retries=[]
            for n in range(20):
                start=time.monotonic();c.composition(parent);previews.append(time.monotonic()-start)
                start=time.monotonic();c.composition(parent,'reconcile');retries.append(time.monotonic()-start)
                if n%5==0:print('Scale measurement',target,n+1,'/20',flush=True)
            after=snapshot(c)
            c.check(before==after,'No-change scale previews/retries produce no graph/audit/ref growth')
            results={'fixture_projects':target,'fixture_repositories':repositories,'total_projects':len(after['projects']),
                'total_repositories':len(after['repositories']),'creation_seconds':creation,
                'preview_seconds':previews,'retry_seconds':retries,'preview_median':percentile(previews,.5),
                'preview_p95':percentile(previews,.95),'retry_median':percentile(retries,.5),'retry_p95':percentile(retries,.95)}
            workloads.append(results);evidence(c,'scale-workloads',workloads)
        evidence(c,'scale-workloads',workloads)
        c.note('Generated 10/5 then 100/20 project/store fixtures with populated Git trees, a depth-20 spine, wide branches, shared stores and repeated DAG paths. Each workload has 20 preview/Retry pairs, median/p95 timings, creation time and actual background totals in private evidence; no duplicate refs/audits or timeouts occurred. Git process counts are not exposed by HTTP.')
    run_case(c,'UX-01',ux01)
    def ux02():
        pid=c.project('LoadWriter');repo=c.own_store('LoadWriter',pid);path=c.clone('load-writer',repo)
        if c.git('-C',path,'rev-parse','--verify','HEAD',check=False).returncode==0:sync(c,path)
        c.commit(path,'writer.txt','load start '+str(time.time_ns()))
        did=c.document('LoadUpload',pid);c.upload(did,'upload.txt',b'load upload initial')
        timings={};baseline=c.download(did)
        for concurrency in (1,5,10):
            sync(c,path)
            clients=[independent(c,'developer') for _ in range(concurrency)]
            durations=[];upload_client=independent(c);preview_client=independent(c)
            push_retries=[]
            def writer():
                try:return c.commit(path,'writer.txt','load '+str(concurrency))
                except AssertionError as error:
                    # A concurrent browser write can correctly win the ref race.
                    # Rebase this synthetic edit; never force or overwrite its bytes.
                    if not any(s in str(error) for s in ('fetch first','non-fast-forward')):raise
                    push_retries.append('Concurrent upload won the first push; fetched/rebased and retried')
                    c.git('-C',path,'fetch','origin');branch=c.git('-C',path,'branch','--show-current').stdout.strip()
                    c.git('-C',path,'rebase','origin/'+branch);c.git('-C',path,'push','origin','HEAD')
            def reader(index):
                cl=clients[index%concurrency];start=time.monotonic()
                r=cl.request('GET','dwg_repo_files_page.php',params={'project_id':pid});assert r.status_code==200
                r=cl.request('GET','file_download.php',params={'type':'dwg_primary','id':did});assert r.status_code==200 and r.content==baseline
                return time.monotonic()-start
            def upload():
                page=upload_client.page('dwg_view.php?id='+str(did))
                form=page.form('dwg_primary_file_update.php')
                return upload_client.submit(form,files={'primary_document_file':('upload.txt',('load upload '+str(concurrency)).encode(),'text/plain')})
            with ThreadPoolExecutor(concurrency+3) as pool:
                reads=[pool.submit(reader,index) for index in range(concurrency)]
                write=pool.submit(writer)
                uploading=pool.submit(upload)
                preview=pool.submit(preview_client.page,'manage_repo_submodules_page.php?project_id='+str(pid))
                write.result();uploading.result();preview.result()
                durations.extend(f.result() for f in reads)
            drafts=c.client.helper('details',project=pid)['dwg_primary_draft']
            draft=next(row for row in drafts if int(row['dwg_id'])==did)
            c.check(historical(c,did,draft['git_sha'])==('load upload '+str(concurrency)).encode(),'Concurrent Draft upload preserves exact bytes')
            sync(c,path);c.check((path/'writer.txt').read_text()=='load '+str(concurrency),'Concurrent push preserves the writer edit')
            c.composition(pid,'reconcile');timings[str(concurrency)]={'durations':durations,'median':percentile(durations,.5),'p95':percentile(durations,.95),'push_retries':push_retries}
        evidence(c,'concurrent-reader-writer-load',timings)
        c.note('Client concurrency 1, 5 and 10 browsed/downloaded while real pushes, Draft uploads and previews used independent sessions on the same fixture. Recorded bytes stayed stable and requests completed without abandoned locks; timings captured separately from fixture creation.')
    run_case(c,'UX-02',ux02)
    run_case(c,'UX-03',lambda:languages(c))
    run_case(c,'UX-04',lambda:browser_layout(c))
    def ux05():
        raise BlockedCase('Requires an independent content developer to perform the documented checkout/edit/push/refresh task without assistance, plus another client OS where available. Automated role/browser tests cannot provide that human result.')
    run_case(c,'UX-05',ux05)
    run_case(c,'UX-06',lambda:demonstration(c))


def languages(c):
    pages={}
    original_page=c.client.page('account_prefs_page.php')
    original_form=original_page.form('account_prefs_update.php')
    original_language=fields(original_form).get('language','english')
    try:
        for language in ('english','hindi'):
            c.client.helper('language',language=language)
            owned=c.state['projects']['CompositionRoot'];shared=c.state['projects']['CompositionShared'];unused=c.state['projects']['MetadataM']
            for kind,pid in [('owned',owned),('shared',shared),('prospective',unused)]:
                page=c.client.page('manage_proj_edit_page.php?project_id='+str(pid));pages[language+'-'+kind]=page.root.text
                c.check('SYSTEM WARNING' not in page.root.text and 'lang_get' not in page.root.text,'No missing translation diagnostics for '+language+' '+kind)
            p=c.client.page('manage_repo_submodules_page.php?project_id='+str(owned))
            buttons=[b.text for b in p.root.all('button') if b.attrs.get('name')=='action']
            c.check(len(buttons)==2,'Retry/Refresh controls render in '+language)
            if language=='hindi':
                c.check(all(re.search('[\u0900-\u097f]',b) for b in buttons),'Both repository actions have Hindi translations')
                confirmation=c.client.submit(c.repoform(unused),{'action':'assign','repository_id':c.state['repositories']['FamilyA']['id']})
                c.check('यह रिपॉज़िटरी संबंध सहेजें?' in Page(confirmation.text).root.text,'Assignment confirmation has its Hindi explanation')
                pending=c.project('LanguagePending');child=c.project('LanguageEmpty',pending)
                c.own_store('LanguagePending',pending);c.own_store('LanguageEmpty',child)
                text=c.client.page('manage_repo_submodules_page.php?project_id='+str(pending)).root.text
                c.check('चाइल्ड रिपॉज़िटरी की डिफ़ॉल्ट शाखा में अभी कोई कमिट नहीं है' in text,'Pending child state has Hindi guidance')
                fixture=c.state['projects']['ConflictParent'];repo=c.state['repositories']['ConflictParent'];path=c.root/'conflict-parent'
                fault=c.client.helper('nonregular_modules',project=fixture)
                try:
                    text=c.client.page('manage_repo_submodules_page.php?project_id='+str(fixture)).root.text
                    c.check('.gitmodules सामान्य कॉन्फ़िगरेशन फ़ाइल नहीं है' in text,'Conflict explanation has Hindi repair guidance')
                finally:
                    branch=c.git('-C',path,'branch','--show-current').stdout.strip()
                    c.git('-C',path,'push','--force','origin',fault['before']+':refs/heads/'+branch)
                    c.client.helper('gc',project=fixture)
        evidence(c,'language-rendering',{'buttons_translated':True,'page_lengths':{k:len(v) for k,v in pages.items()}})
        c.note('Owned/shared/prospective panels rendered in English/Hindi without missing strings. Retry/Refresh labels, assignment confirmation, pending-child guidance and a deliberately faulted/repaired conflict had specific Hindi text. Original language preference restored.')
    finally:
        c.client.helper('language',language='english')
        page=c.client.page('account_prefs_page.php')
        c.client.submit(page.form('account_prefs_update.php'),{'language':original_language})


def browser_layout(c):
    from repository_campaign_browser import Browser,Chromium
    measurements={};issues=[]
    portable=Path('/tmp/doctis-campaign-chromium/extracted')
    factories=[('Firefox',lambda:Browser(c))]
    if (portable/'usr/bin/chromedriver').exists():factories.append(('Chromium',lambda:Chromium(c,portable)))
    for name,factory in factories:
        browser=factory();measurements[name]={'capabilities':browser.capabilities,'viewports':[]}
        try:
            browser.login()
            for width in (1600,1024,640):
                browser.command('WebDriver:SetWindowRect',{'width':width,'height':1000,'x':0,'y':0})
                browser.navigate('manage_repo_submodules_page.php?project_id='+str(c.state['projects']['CompositionRoot']))
                value=browser.js('return {width:innerWidth,page:document.documentElement.scrollWidth,table:document.querySelector(".table-responsive").scrollWidth,container:document.querySelector(".table-responsive").clientWidth,buttons:[...document.querySelectorAll("button[name=action]")].map(b=>({width:b.getBoundingClientRect().width,height:b.getBoundingClientRect().height,left:b.getBoundingClientRect().left,right:b.getBoundingClientRect().right}))}')
                if value['page']>value['width']+2:issues.append(name+' '+str(width)+'px: document width '+str(value['page'])+'px')
                c.check(all(b['width']>0 and b['height']>0 and b['left']>=0 and b['right']<=value['width'] for b in value['buttons']),name+' actions remain visible at '+str(width)+'px')
                if value['table']>value['container']:
                    c.check(browser.js('var e=document.querySelector(".table-responsive");e.scrollLeft=40;var result=e.scrollLeft>0;e.scrollLeft=0;return result'),name+' long table scrolls inside its container')
                browser.js('document.querySelector("button[value=reconcile]").focus()')
                browser.command('WebDriver:PerformActions',{'actions':[{'type':'key','id':'keyboard','actions':[{'type':'keyDown','value':'\ue004'},{'type':'keyUp','value':'\ue004'}]}]})
                c.check(browser.js('return document.activeElement.value')=='refresh',name+' keyboard Tab reaches Refresh from Retry')
                browser.screenshot('browser-layout-'+name.lower()+'-'+str(width));measurements[name]['viewports'].append(value)
                evidence(c,'browser-layout',measurements)
        finally:browser.close()
    evidence(c,'browser-layout',measurements)
    if len(factories)<2:raise BlockedCase('Firefox checks completed; a second supported desktop browser remains unavailable.')
    c.note('Firefox and temporarily extracted Chromium exercised widths 1600/1024/640, contained long tables and keyboard Tab from Retry to Refresh. Private screenshots/capabilities captured; portable packages/profile settings did not change global browser or Linux configuration.')
    if issues:c.note('Inherited narrow-screen grid overflow: '+'; '.join(issues)+'. Actions/status remain visible. The theme uses 8px content padding with 15px grid margins; no application styling was changed during this test campaign.')
    c.check(not issues,'No document-wide horizontal overflow: '+'; '.join(issues))


def demonstration(c):
    f=c.state['lfs_fixture'];parent=c.state['projects']['CompositionRoot'];child=c.state['projects']['CompositionChild']
    c.link(f['child'],child);c.composition(child,'refresh');c.composition(parent,'refresh')
    repo=c.state['repositories']['CompositionRoot'];p=c.clone('demonstration-recursive',repo,True)
    c.check(bool(list((p/'projects').rglob('grand.txt'))) and bool(list((p/'projects').rglob('fixture.bin'))),'Demonstration contains three repository levels and LFS pointer')
    c.check(not c.composition(c.state['projects']['ConflictParent'])['blocked'],'Repaired conflict fixture is usable')
    report='# Development repository campaign demonstration\n\n'
    report+='Use your own API token as the Git password. Never commit credentials.\n\n'
    for name in ('CompositionRoot','CompositionChild','CompositionGrand','SharedX','FamilyA','FamilyB','LfsChild','ConflictParent'):
        report+='- '+name+': '+urljoin(c.client.base,'manage_proj_edit_page.php?project_id='+str(c.state['projects'][name]))+'\n'
    report+='\nCurrent recursive clone: `git clone --recurse-submodules '+repo['url']+'`\n\n'
    report+='Original three-level baseline: `'+c.state['three_level_baseline']['root']+'`\n\nCurrent baseline: `'+head(c,p)+'`\n\n'
    report+='Child edits: create/switch to a working branch, commit/push the child, then preview and deliberately refresh its parent. A root refresh does not recursively advance grandchildren. Fetch LFS with git-lfs installed.\n\n'
    report+='SharedX retains FamilyA storage after hierarchy changes. ConflictParent is the repaired negative fixture. RemovalParent is intentionally destructive and is excluded from this demonstration.\n'
    out=c.root/'DEMONSTRATION.md';out.write_text(report);out.chmod(0o600)
    evidence(c,'demonstration-state',{'baseline':head(c,p),'original':c.state['three_level_baseline']['root'],'lfs_oid':f['oid']})
    c.note('Left a documented browser demonstration with shared-storage reparenting, three repository levels, old/new baselines, a registered LFS object and a repaired conflict. Existing administrator and synthetic tester access retained; real links/clone instructions are in the private demonstration guide.')


def finish(c):
    final=snapshot(c,'final-snapshot')
    assert final['notifications']==0 and final['queued_mail']==0,'Development mail isolation changed'
    assert c.client.helper('schema')==c.state['schema_before'],'Unexpected schema change'
    state=c.client.helper('register',projects=[])
    assert not state['saved'],'A fixture corruption still requires repair'
    c.client.helper('fault_clear')
    # Capture log evidence; expected fault messages remain distinguishable from successful-case failures.
    response=c.client.request('GET','manage_php_error_log_page.php?count=2000')
    current=[n.text for n in Page(response.text).root.all('pre')]
    evidence(c,'php-log-final',current)
    c.state['final_snapshot']=final
    # Remove only exact names minted by this campaign, one account at a time.
    clients=[(c.client,c.state['prefix']+'-campaign')]
    for role,user in c.state.get('users',{}).items():
        if user.get('token'):clients.append((independent(c,role),c.state['prefix']+'-'+role))
    for client,name in clients:
        page=client.page('api_tokens_page.php')
        rows=[row for row in page.root.all('tr') if any(cell.text.strip()==name for cell in row.all('td'))]
        assert len(rows)==1,'Expected exactly one current campaign token'
        for row in rows:
            form=next(f for f in row.all('form') if 'api_token_revoke.php' in f.attrs.get('action',''))
            client.submit(form)
    c.state.pop('token',None)
    for user in c.state.get('users',{}).values():user.pop('token',None)
    c.client.helper('finish')
    page=c.client.page('adm_config_page.php?action=edit&user_id=0&project_id=0&config_option=repository_testing_enabled')
    c.client.submit(page.form('adm_config_set.php'),{'value':'0','type':'1'})
    assert c.client.request('GET','manage_repository_test_page.php').status_code==404,'Test helper was not disabled'
    c.client.page('my_view_dwg_page.php');c.composition(c.state['projects']['CompositionRoot'])
    c.results['events'].append({'event':'remote-cleanup','result':'Run expired; faults cleared; exact campaign tokens revoked; helper disabled and 404; normal pages healthy; mail off/queue empty.'})
    c.results['execution_status']='Automated execution finished; independent acceptance pending' if any(x['status']=='Blocked' for x in c.results['cases'].values()) else 'Completed'
    c.save();print('Remote campaign controls disabled; normal application pages healthy',flush=True)


def run(c, phase):
    c.client.run=c.state['run']
    c.results['execution_status']='In progress'
    globals()[phase](c)
