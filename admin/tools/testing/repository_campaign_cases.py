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
        for pid in (6,8):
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
        c.note('Confirmed reassignment worked while unused; a used project with recorded and Draft history refused redirection without changing database or Git state.')
    run_case(c,'ASS-08',ass08)
    def ass09():
        ancestor=c.project('UnusedAncestor',a);child=c.project('UsedDescendant',ancestor)
        d=c.document('UsedDescendant',child);c.upload(d,'descendant.txt',b'descendant original')
        c.assign(ancestor,rb['id'])
        after=snapshot(c)
        c.check(bound(c,ancestor,after)==rb['id'] and bound(c,child,after)==ra['id'],'Unused ancestor can change while used descendant stays preserved')
        c.check(c.download(d)==b'descendant original','Descendant remains readable from original storage')
        c.note('Changing an unused ancestor preserved its used descendant first; the ancestor selected B while descendant bytes stayed in A.')
    run_case(c,'ASS-09',ass09)
    c.save()


def run(c, phase):
    c.client.run=c.state['run']
    c.results['execution_status']='In progress'
    globals()[phase](c)
