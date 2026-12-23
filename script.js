const MITRA=[
  ['img/mitra/bpd-diy.png','Bank BPD DIY','Bank BPD DIY'],
  ['img/mitra/kai.png','Kereta Api Indonesia','Kereta Api Indonesia'],
  ['img/mitra/telkom.png','PT Telkom Indonesia','PT Telkom Indonesia'],
  ['img/mitra/pertamina.png','Pertamina','Pertamina'],
  ['img/mitra/ui.png','Universitas Indonesia','Universitas Indonesia'],
  ['img/mitra/bnsp.png','Badan Nasional Sertifikasi Profesi','Badan Nasional<br>Sertifikasi Profesi'],
  ['img/mitra/kemnaker.png','Kementerian Ketenagakerjaan','Kementerian<br>Ketenagakerjaan'],
  ['img/mitra/unu-yogyakarta.png','Universitas Nahdlatul Ulama Yogyakarta','Universitas Nahdlatul<br>Ulama Yogyakarta'],
  ['img/mitra/ugm.png','Universitas Gadjah Mada','Universitas<br>Gadjah Mada'],
  ['img/mitra/uny.png','Universitas Negeri Yogyakarta','Universitas<br>Negeri Yogyakarta']
];
const $=id=>document.getElementById(id);
$('why').innerHTML=[['100% VALID','Sertifikasi BNSP Resmi','Sertifikat kompetensi berlisensi Badan Nasional Sertifikasi Profesi yang diakui secara nasional dan meningkatkan daya saing karier.'],['INDUSTRY READY','Kurikulum Berbasis SKKNI','Materi terstruktur mengacu penuh pada SKKNI untuk menjawab kebutuhan nyata industri.'],['EXPERT MENTORS','Instruktur Praktisi Ahli','Dibimbing langsung oleh asesor dan praktisi HR senior berpengalaman di BUMN, multinasional, dan konsultan manajemen.'],['HYBRID LEARNING','Fleksibel (Online & Offline)','Bebas memilih kelas daring interaktif, tatap muka di Yogyakarta/Jakarta, maupun In-House Training di perusahaan Anda.']]
.map(([t,h,p])=>`<div class="card pad" style="border-top:3px solid var(--r)"><span class="tag">${t}</span><h3 style="margin-top:14px">${h}</h3><p>${p}</p></div>`).join('');
// Format: [img, kategori, judul, pengajar, rating, peserta, harga, metode, jadwal, lokasi, fasilitas]
const P=[
  ['img/program/program1.jpg','Seminar & Workshop','Kuasai Dasar Microsoft Word untuk Pemula','Annisa Anina Novara','4.95','1.240','Rp155.000','','Jadwal: hubungi admin','Hubungi admin','Sertifikat BNSP*'],
  ['img/program/program2.jpg','In-House Training Korporasi','Strategic Human Capital & Talent Management','Hendra Wijaya, CHRP','4.9','860','Rp4.200.000','','Jadwal: hubungi admin','Hubungi admin','Sertifikat BNSP*'],
  ['img/program/program3.jpg','Sertifikasi BNSP','Training of Trainer (ToT) Level 3 & 4','Dr. Ratna Sari, M.Pd.','4.95','1.520','Rp3.800.000','','Jadwal: hubungi admin','Hubungi admin','Sertifikat BNSP*'],
  ['img/program/program3.jpg','Sertifikasi BNSP','ToT Level 6 "Master Trainer"','Tim Instruktur Trilogika','','','Rp5.999.000','Full Offline','Jadwal: hubungi admin','Hubungi admin','Sertifikat BNSP*'],
  ['img/program/program2.jpg','Sertifikasi BNSP','ToT Level 4 "Instruktur"','Tim Instruktur Trilogika','','','Lihat Detail','Full Online','Jadwal: hubungi admin','Zoom Meeting','Sertifikat BNSP*'],
  ['img/program/program1.jpg','Sertifikasi BNSP','Bootcamp Digital Marketing','Tim Instruktur Trilogika','','','Rp999.000','Full Online','Jadwal: hubungi admin','Zoom Meeting','Sertifikat BNSP*'],
  ['img/program/program1.jpg','Sertifikasi BNSP','Chef de Partie','Tim Instruktur Trilogika','','','Rp4.500.000','Hybrid','Jadwal: hubungi admin','Hubungi admin','Sertifikat BNSP*'],
  ['img/program/program2.jpg','Sertifikasi BNSP','Demi Chef Online','Tim Instruktur Trilogika','','','Rp2.000.000','Full Online','Jadwal: hubungi admin','Zoom Meeting','Sertifikat BNSP*'],
  ['img/program/program3.jpg','Sertifikasi BNSP','Demi Chef Surabaya','Tim Instruktur Trilogika','','','Rp2.500.000','Full Offline','Jadwal: hubungi admin','Hubungi admin','Sertifikat BNSP*']
];
const ICON_CAL=`<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>`;
const ICON_PIN=`<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>`;
const ICON_CERT=`<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="6"/><path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11"/></svg>`;
let kat='Semua Program',progPage=0,progCount=0,progOffset=0,progPagesCount=0;
const perView=()=>window.innerWidth<=800?1:3;
function renderProgPages(totalPages){
  const wrap=$('progPages');
  if(progPagesCount!==totalPages){
    progPagesCount=totalPages;
    wrap.innerHTML=Array.from({length:totalPages},(_,i)=>`<button class="prog-page" type="button" aria-label="Halaman ${i+1}">${i+1}</button>`).join('');
    wrap.querySelectorAll('.prog-page').forEach((btn,i)=>btn.onclick=()=>{progPage=i;updateProg()});
  }
  wrap.querySelectorAll('.prog-page').forEach((btn,i)=>{
    const on=i===progPage;
    btn.classList.toggle('active',on);
    btn.setAttribute('aria-current',on?'page':'false');
  });
}
function updateProg(){
  const pv=perView();
  const totalPages=Math.max(1,Math.ceil(progCount/pv));
  if(progPage>=totalPages)progPage=totalPages-1;
  if(progPage<0)progPage=0;
  const track=$('list'),first=track.firstElementChild;
  const gap=parseFloat(getComputedStyle(track).gap)||0;
  const step=first?first.getBoundingClientRect().width+gap:0;
  const startIdx=Math.min(progPage*pv,Math.max(0,progCount-pv));
  progOffset=startIdx*step;
  track.style.transform=`translateX(-${progOffset}px)`;
  $('progPrev').disabled=progPage<=0;
  $('progNext').disabled=progPage>=totalPages-1;
  renderProgPages(totalPages);
}
function show(){
  const q=$('cari').value.toLowerCase();
  const d=P.filter(p=>(kat==='Semua Program'||kat==='Program Populer'||p[1]===kat)&&p[2].toLowerCase().includes(q));
  progCount=d.length;
  progPage=0;
  $('list').innerHTML=d.map(([i,k,n,a,r,j,h,m,jd,lok,fas])=>{const info=m?`<span><b>${m}</b></span>`:`<span>⭐ <b>${r}</b><br>${j} peserta bergabung</span>`;return`<div class="card"><img src="${i}" alt="${n.replace(/"/g,'&quot;')}" draggable="false"><div class="pad"><span class="tag">${k}</span><h3>${n}</h3><p>${a}</p><ul class="prog-meta"><li>${ICON_CAL}<span>${jd}</span></li><li>${ICON_PIN}<span>${lok}</span></li><li>${ICON_CERT}<span>${fas}</span></li></ul><div class="foot">${info}<span class="price">${h}</span></div></div></div>`}).join('');
  $('kosong').hidden=d.length>0;
  $('progSlider').hidden=d.length===0;
  $('progPages').hidden=d.length===0;
  updateProg();
}
$('progPrev').onclick=()=>{progPage--;updateProg()};
$('progNext').onclick=()=>{progPage++;updateProg()};
window.addEventListener('resize',updateProg);
(()=>{
  const vp=$('progViewport'),track=$('list');
  let startX=0,dx=0,dragging=false,pid=null;
  vp.addEventListener('pointerdown',e=>{
    if(e.pointerType==='mouse'&&e.button!==0)return;
    if(progCount<=perView())return;
    dragging=true;pid=e.pointerId;startX=e.clientX;dx=0;
    vp.classList.add('dragging');
    vp.setPointerCapture(pid);
  });
  vp.addEventListener('pointermove',e=>{
    if(!dragging||e.pointerId!==pid)return;
    dx=e.clientX-startX;
    track.style.transform=`translateX(${-progOffset+dx}px)`;
  });
  function end(e){
    if(!dragging||e.pointerId!==pid)return;
    dragging=false;
    vp.classList.remove('dragging');
    const thr=Math.min(60,vp.clientWidth*0.16);
    if(Math.abs(dx)>thr)progPage+=dx<0?1:-1;
    updateProg();
    dx=0;pid=null;
  }
  vp.addEventListener('pointerup',end);
  vp.addEventListener('pointercancel',end);
})();
['Semua Program','Program Populer','Sertifikasi BNSP','Seminar & Workshop','In-House Training Korporasi'].forEach((k,i)=>{const b=document.createElement('button');b.className='btn'+(i?'':' on');b.textContent=k;b.onclick=()=>{kat=k;document.querySelectorAll('#chips button').forEach(x=>x.classList.toggle('on',x===b));show()};$('chips').append(b)});
$('cari').oninput=show;show();
(()=>{
  const vp=$('heroViewport'),track=$('heroTrack');
  const slides=track.children,dots=document.querySelectorAll('#heroDots .hero-dot');
  const total=slides.length;
  let idx=0,startX=0,dx=0,dragging=false,pid=null;
  function go(n){
    idx=(n%total+total)%total;
    track.style.transform=`translateX(-${idx*100}%)`;
    dots.forEach((d,i)=>{const on=i===idx;d.classList.toggle('active',on);d.setAttribute('aria-selected',on)});
  }
  $('heroPrev').onclick=()=>go(idx-1);
  $('heroNext').onclick=()=>go(idx+1);
  dots.forEach((d,i)=>d.onclick=()=>go(i));
  vp.addEventListener('pointerdown',e=>{
    if(e.target.closest('button'))return;
    if(e.pointerType==='mouse'&&e.button!==0)return;
    dragging=true;pid=e.pointerId;startX=e.clientX;dx=0;
    vp.classList.add('dragging');
    vp.setPointerCapture(pid);
  });
  vp.addEventListener('pointermove',e=>{
    if(!dragging||e.pointerId!==pid)return;
    dx=e.clientX-startX;
    track.style.transform=`translateX(calc(-${idx*100}% + ${dx}px))`;
  });
  function end(e){
    if(!dragging||e.pointerId!==pid)return;
    dragging=false;
    vp.classList.remove('dragging');
    const thr=Math.min(60,vp.clientWidth*0.18);
    if(Math.abs(dx)>thr)go(idx+(dx<0?1:-1));
    else go(idx);
    dx=0;pid=null;
  }
  vp.addEventListener('pointerup',end);
  vp.addEventListener('pointercancel',end);
  go(0);
})();
const TESTIMONI=[
  {
    img:'img/testimoni/testimoni1.jpg',
    nama:'Dian Lestari (Learning & Development Specialist)',
    desk:'Penerapan asesmen kompetensi dan sertifikasi SDM berbasis SKKNI.',
    durasi:'03:15',
    progress:40,
    link:'https://www.youtube.com/' // ganti dengan link video YouTube Dian Lestari
  },
  {
    img:'img/testimoni/testimoni2.jpg',
    nama:'Andi Setiawan (HR Manager)',
    desk:'Transformasi kapabilitas kepemimpinan melalui program In-House Training kustom.',
    durasi:'04:25',
    progress:33,
    link:'https://www.youtube.com/' // ganti dengan link video YouTube Andi Setiawan
  },
  {
    img:'img/testimoni/testimoni3.jpg',
    nama:'Fiqri Hidayat (IT & Operations Lead)',
    desk:'Perjalanan meraih sertifikasi Training of Trainer Level 4 KKNI.',
    durasi:'02:45',
    progress:49,
    link:'https://www.youtube.com/' // ganti dengan link video YouTube Fiqri Hidayat
  }
];
const PLAY_SVG=`<svg class="vid-play" viewBox="0 0 68 48" aria-hidden="true"><rect x="0" y="0" width="68" height="48" rx="12" fill="#e12525"/><polygon points="27,14 45,24 27,34" fill="#fff"/></svg>`;
$('vid').innerHTML=TESTIMONI
.map(v=>`<div class="card"><a class="vid-thumb" href="${v.link}" target="_blank" rel="noopener noreferrer" aria-label="Tonton Video Testimoni — ${v.nama}"><img src="${v.img}" alt="Video Testimoni — ${v.nama}">${PLAY_SVG}<span class="vid-dur">${v.durasi}</span><span class="vid-bar"><span style="width:${v.progress}%"></span></span></a><div class="pad"><h3>Video Testimoni — ${v.nama}</h3><p>${v.desk}</p></div></div>`).join('');
$('mitra').innerHTML=MITRA
.map(([src,alt,label],i)=>`<div class="card mitra"><div class="mitra-logo"><img src="${src}" alt="${alt}"></div><div class="mitra-name${i<5?' single':''}"><span>${label}</span></div></div>`).join('');
$('burger').onclick=()=>$('menu').classList.toggle('open');
const toTop=$('toTop');
const toggleToTop=()=>toTop.classList.toggle('show',window.scrollY>300);
window.addEventListener('scroll',toggleToTop,{passive:true});
toTop.onclick=()=>window.scrollTo({top:0,behavior:'smooth'});
toggleToTop();