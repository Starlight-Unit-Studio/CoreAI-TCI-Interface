'use strict';
const fs=require('node:fs');
const path=require('node:path');
const assert=require('node:assert/strict');
const vm=require('node:vm');
const root=path.join(__dirname,'..');
const read=p=>fs.readFileSync(path.join(root,p),'utf8');
const h=read('app.html'), chat=read('js/console-app.js');
const project=read('js/coreui-projects.js');
const folding=read('js/coreui-sidebar-fold.js');
const navCSS=read('css/coreui-sidebar-refresh.css');
const themeCSS=read('css/coreui-project-theme.css');
const id=x=>(h.match(new RegExp('id="'+x+'"','g'))||[]).length;
for(const k of ['btnSettings','btnLogout','btnNewSession','pinnedZone',
  'pinnedSessionList','sidebarPinnedProjects','sidebarPinnedEmpty','pinnedCount',
  'sidebarPinnedToggle','sidebarProjectsToggle',
  'sidebarRecentToggle','projectsNav','projectsNavList','sessionZoneLabel',
  'sessionList','sessionArchiveToggle','coreuiProjectHome']){
  assert.equal(id(k),1,'unique sidebar item '+k);
}
assert(!h.includes('id="btnProtocols"'),'duplicate protocols sidebar shortcut removed');
assert(h.includes('class="ren-matrix-svg"') && h.includes('class="core-ticker"'),
  'original animated logo and ticker remain in place');
assert(h.indexOf('class="core-ticker"') < h.indexOf('id="btnNewSession"'),
  'navigation starts directly below the existing ticker');
assert(h.indexOf('id="projectsNav"') < h.indexOf('id="pinnedZone"') &&
  h.indexOf('id="pinnedZone"') < h.indexOf('class="locked-chats-nav"') &&
  h.indexOf('id="pinnedZone"') < h.indexOf('id="sessionList"'),
  'required Projekte, Angeheftet, Letzte navigation order');
assert(!/<section class="pinned-zone"[^>]*hidden/.test(h) &&
  h.includes('id="sidebarPinnedEmpty"'),
  'Angeheftet must remain discoverable even when no chat/project is pinned');
assert(h.indexOf('id="btnSettings"') < h.indexOf('class="core-ticker"') &&
  h.indexOf('id="btnLogout"') < h.indexOf('class="core-ticker"'),
  'header icons not a space-consuming footer');
// 0.8.54: the recent (or archived) chats come grouped by time, after the pinned ones.
assert(chat.includes('var grouped = groupSessionsByTime(state.showArchived ? archiveChats : recentChats);') &&
  chat.includes('var shownSessions = pinnedChats.concat(grouped.sessions);') &&
  chat.includes('pinnedSessionListEl : sessionListEl') &&
  chat.includes('var pinnedChats = state.sessions.filter(function(s) { return !!s.pinned && !s.archived; });'),
  'pinned chats from projects and standalone sessions are rendered separately from recent/archive');
assert(project.includes('function renderPinnedProjects()') &&
  project.includes("projects.filter(function(p) { return !!p.pinned; })") &&
  project.includes("runAction('pin',p.id);") &&
  project.includes('renderPinnedProjects();'),
  'existing pinned projects must be clickable and removable beneath Projekte');
assert(chat.includes("dbSessionAction({action:'pin'") &&
  chat.includes('session-row-more'), 'pin/unpin reachable without opening chat');
assert(chat.includes('dbArchiveSession(s.id)') &&
  chat.includes('dbDeleteSession(s.id, !s.archived)') &&
  chat.includes('dbRenameSession(s.id'), 'existing chat management still reachable');
for(const name of ['pinned','recent']){
  assert(folding.includes(name+': document.')||folding.includes(name+': document.querySelector'),
    'folded section wired '+name);
  assert(h.includes('data-sidebar-fold="'+name+'"'), 'toggle in markup '+name);
}
assert(folding.includes('localStorage.setItem') && folding.includes("aria-expanded"),
  'independent fold UI preference persisted and accessible');
assert(navCSS.includes('.sidebar-section-folded') &&
  navCSS.includes('.pinned-session-list') &&
  navCSS.includes('.sidebar-pinned-project-list') &&
  navCSS.includes('.sidebar-pinned-empty') &&
  navCSS.includes('.drawer-footer') &&
  navCSS.includes('.core-ticker'), 'foldable pinned section remains compact and touch-friendly');
assert(themeCSS.includes('var(--cx)') &&
  themeCSS.includes('var(--panel)') &&
  themeCSS.includes('.project-modal') &&
  themeCSS.includes('.project-source-row') &&
  themeCSS.includes('body.project-home-active .drawer'),
  'project home, sources, settings and sidebar adopt native CoreAI theme');
assert(h.includes('class="sidebar-projects-link"') &&
  !h.includes('data-sidebar-fold="projects"') &&
  project.includes("$('sidebarProjectsToggle').addEventListener('click',openDirectory)") &&
  project.includes("function renderDirectory()") &&
  !project.slice(project.indexOf('function renderSidebar()'),project.indexOf('function refreshLocked()')).includes('projects.forEach(') &&
  h.includes('class="locked-chats-nav"'),
  'single projects link opens the directory; no nested project folders or chats; locked chats stay separate');

// 0.7.27: Native CoreAI shape, accents and collapsed desktop controls.
assert(themeCSS.includes('.app-body .chat-menu') &&
  themeCSS.includes('.app-body .chat-dialog-box') &&
  themeCSS.includes('linear-gradient(90deg,var(--cx),var(--amb),transparent)'),
  'chat menu/dialogs must retain CoreAI geometric accents');
assert(themeCSS.includes('.app-body #sidebarControl:not(:checked) ~ .drawer #btnSettings') &&
  themeCSS.includes('.app-body #sidebarControl:not(:checked) ~ .drawer #btnLogout') &&
  themeCSS.includes('.app-body #sidebarControl:not(:checked) ~ .drawer .drawer-close'),
  'collapsed desktop sidebar must expose fold, settings and logout buttons');
assert(themeCSS.includes('body.project-home-active .project-chat-result') &&
  themeCSS.includes('clip-path:polygon('),
  'projects and chat controls retain angular CoreAI geometry');
// Behavioral regression: the heading counts both sources and remains visible
// with an empty state. It must not disappear when the archive view is active.
const start=chat.indexOf('  function syncPinnedSection() {');
const end=chat.indexOf('  // ── Session-Liste rendern',start);
assert(start>=0 && end>start,'pinned count/visibility helper missing');
const chatRows={children:[]},projectRows={children:[]};
const zone={hidden:true},count={textContent:''},empty={hidden:true};
const ctx={pinnedSessionListEl:chatRows,pinnedProjectListEl:projectRows,
  pinnedZone:zone,pinnedCountEl:count,pinnedEmptyEl:empty};
vm.runInNewContext(chat.slice(start,end)+'\nthis.update = syncPinnedSection;',ctx);
ctx.update();
assert.equal(zone.hidden,false,'pinned area must be visible with zero items');
assert.equal(empty.hidden,false,'zero pinned entries should show a small empty state');
assert.equal(count.textContent,'0');
chatRows.children=[{}];
projectRows.children=[{},{}];
ctx.update();
assert.equal(count.textContent,'3','pinned chats and projects share one total');
assert.equal(empty.hidden,true,'real pins replace empty state');

// Exercise actual project renderer: only pinned projects get sidebar entries,
// sorted by name, and the shortcuts open/unpin the existing server-backed items.
const projectStart=project.indexOf('  function renderPinnedProjects() {');
const projectEnd=project.indexOf('  function refreshLocked()',projectStart);
assert(projectStart>=0 && projectEnd>projectStart,'pinned project renderer missing');
const list={children:[],replaceChildren(){this.children=[];},
  appendChild(x){this.children.push(x);}};
const element=(tag,cls,text)=>({tag,cls,textContent:text||'',children:[],
  appendChild(x){this.children.push(x);},
  setAttribute(name,value){this[name]=value;}});
const opened=[],unpinned=[];let countUpdates=0;
const pctx={
  $:id=>id==='sidebarPinnedProjects'?list:null,
  projects:[{id:'z',name:'Zeta',pinned:true},
    {id:'n',name:'Not pinned',pinned:false},
    {id:'a',name:'Alpha',pinned:true}],
  el:element,
  label:(t,c)=>element('span',c,t),
  action:(t,fn,c)=>Object.assign(element('button',c,t),{click:fn}),
  ICON_FOLDER_CLOSED:'<svg></svg>',
  openProject:id=>opened.push(id),
  runAction:(cmd,id)=>unpinned.push([cmd,id]),
  chatApp:()=>({syncPinnedSection:()=>{countUpdates++;}}),
};
vm.runInNewContext(project.slice(projectStart,projectEnd)+
  '\nthis.draw=renderPinnedProjects;',pctx);
pctx.draw();
assert.equal(list.children.length,2,'only pinned projects render');
assert.equal(list.children[0].children[0].children[1].textContent,'Alpha',
  'pinned project shortcuts must be alphabetized');
list.children[0].children[0].click();
list.children[1].children[1].click({stopPropagation(){}});
assert.deepEqual(opened,['a'],'pinned shortcut opens its actual project');
assert.equal(JSON.stringify(unpinned),JSON.stringify([['pin','z']]),'unpin uses existing server-backed action');
assert.equal(countUpdates,1,'project refresh updates shared pinned count');

const version=read('VERSION').trim();
assert(/^\d+\.\d+\.\d+$/.test(version), 'application version must be a numeric triple');
assert(h.includes('N-73 // v'+version),
  'Ren matrix must display the same current application version');
console.log('PASS: CoreAI sidebar sections and project theme '+version);
