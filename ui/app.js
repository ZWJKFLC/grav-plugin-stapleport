import QRCode from 'qrcode'
import {getAddress} from 'ethers'
import {assert,explorer,isTest,request,send,validate,validHash} from './network.js'

const $ = id => document.getElementById(id)
const show = (id,visible=true) => { $(id).hidden = !visible }
const put = (id,text) => { $(id).textContent = text }
let zh = navigator.language.startsWith("zh")
const t = (en,cn) => zh ? cn : en
let a, account, busy=false, polling=false, submitted=false, state='loading', rate='', issue=''
const statusPath = '?sp_status='+new URLSearchParams(location.search).get('sp_checkout')
const lock = ()=>'collect:sent:'+a.id
function link(el,hash) {
  if (!validHash(hash) || !explorer(a)) return
  $(el).href=explorer(a)+'/tx/'+hash
  show(el)
}
function remaining() {
  if (!a) return
  const s=Math.max(0,Math.ceil((a.expiresAt-Date.now())/1000))
  put('time',['pending','confirming','unavailable'].includes(state) ? [Math.floor(s/60),s%60].map(v=>String(v).padStart(2,'0')).join(':') : '')
  if (Date.now() >= a.expiresAt) show('active',false)
}
function draw() {
  const test = !a || isTest(a)
  const active = !!a && state==='pending' && !submitted && Date.now()<a.expiresAt
  document.documentElement.lang=zh?'zh':'en'
  put('language',zh?'English':'中文')
  put('network',!a?'Collect':test?t('Test network · ','测试网络 · ')+a.chainId:'BNB Smart Chain Mainnet · 56')
  put('title',t('Order total','订单金额'))
  put('total',a?a.amount+' '+a.symbol:'…')
  put('rate',rate)
  put('note',!a?'':test?t('Use the listed test network in your wallet. Test payments have no monetary value.','请在钱包中使用上方测试网络。测试付款没有实际价值。'):t('Real payment. Send only USDT on BSC. Keep BNB for gas.','正式付款。只接受 BSC 上的 USDT，保留 BNB 支付手续费。'))
  const labels = {
    loading:t('Checking…','正在核对…'),pending:submitted?t('Sent or awaiting signature. Do not resend.','已发起付款或等待签名，请勿重复付款。'):t('Waiting for payment · checking automatically','等待付款 · 自动验款中'),
    test_paid:t('Test payment confirmed','测试已到账'), paid:t('Payment confirmed','已确认收款'),
    review:t('Needs review. Do not pay again.','待核对，请勿再次付款。'),confirming:t('Waiting for confirmation','等待链上确认'),
    expired:t('Payment window closed','支付已过期'),unavailable:t('Verification unavailable. Do not pay.','暂时无法验款，请勿支付。')
  }
  put('state',labels[state])
  show('active',active)
  put('connect',account?account.slice(0,6)+'…'+account.slice(-4):t('Connect wallet','连接钱包'))
  show('send',Boolean(account))
  put('send',t('Switch & pay','切换网络并付款'))
  put('qrLabel',t('Or scan address · exact amount only','或扫码获取地址 · 请按准确金额转账'))
  put('copy',t('Copy','复制地址'))
  put('scan',t('Explorer ↗','浏览器 ↗'))
  put('receipt',t('View transaction ↗','查看交易 ↗'))
  put('warning',t('Stop if your wallet shows a security warning. Never share a recovery phrase.','如钱包出现安全警告，请停止操作。不要提供助记词。'))
  const done=['paid','test_paid','review','expired'].includes(state)
  const paid=['paid','test_paid'].includes(state)
  show('done',done)
  put('badge',paid?'✓':'!')
  put('result',labels[state])
  put('detail',test?t('No fulfillment. Test coins have no monetary value.','未触发发货，测试币没有实际价值。'):paid?t('The shop verifies settlement separately.','商户将独立核验到账结果。'):t('Contact the shop before taking any further action.','请先联系商户核对。'))
  put('message',issue)
  for (const b of document.querySelectorAll('button:not(#language)')) b.disabled=busy || state==='loading'
  remaining()
}
async function mount(invoice) {
  validate(invoice)
  const src=await QRCode.toDataURL(invoice.address,{margin:4,width:296})
  a=invoice
  $('qr').src=src
  put('address',a.address)
  const scan = explorer(a)
  if (scan) $('scan').href=scan+'/address/'+a.address
  show('scan',Boolean(scan))
  const saved=localStorage.getItem(lock())
  submitted=!!saved
  link('receipt',saved)
}
async function check() {
  assert(/^.sp_status=[a-f0-9]{48}$/.test(statusPath))
  const data=await request(statusPath)
  if (!a) await mount(data.invoice)
  rate=data.rate.replace(/ · (\d{4}-\d{2}-\d{2})$/, '\n$1')
  assert(JSON.stringify(a)===JSON.stringify(data.invoice))
  assert(['pending','confirming','paid','test_paid','expired','review'].includes(data.state))
  return data.state
}
async function poll() {
  if (polling || busy || ['paid','test_paid','expired','review'].includes(state)) return
  polling=true
  try { state=await check(); if (state!=='pending') issue='' }
  catch {state='unavailable'}
  finally {polling=false; draw()}
}
async function protect() {
  assert(!submitted && !localStorage.getItem(lock()))
  state=await check()
  assert(state==='pending' && Date.now()+15000<a.expiresAt && !localStorage.getItem(lock()))
  localStorage.setItem(lock(),'waiting')
  submitted=true
  draw()
}
function action(id,fn) {
  $(id).onclick=async()=>{
    if (busy) return
    busy=true
    issue=t('Working…','处理中…')
    draw()
    try { await fn(); issue='' }
    catch(e) {
      if (e.code===4001 && id==='send' && submitted && localStorage.getItem(lock())==='waiting') {
        localStorage.removeItem(lock())
        submitted=false
      }
      issue=submitted?t('Check the transaction before retrying.','请先核对交易，勿重复支付。'):
        id==='connect'?t('Open in an EVM wallet browser and approve connection.','请使用支持 EVM 的钱包浏览器并授权连接。'):
        t('Could not complete. Check your wallet and network.','未能完成，请核对钱包和网络。')
    }
    finally {busy=false;draw()}
  }
}
$('language').onclick=()=>{zh=!zh;draw()}
action('connect',async()=>{
  account=getAddress((await window.ethereum.request({method:'eth_requestAccounts'}))[0])
})
action('copy',async()=>{
  await navigator.clipboard.writeText(a.address)
  setTimeout(()=>put('copy',t('Copied','已复制')),0)
  setTimeout(draw,1800)
})
action('send',async()=>{
  const tx=await send(a,window.ethereum,account,protect)
  localStorage.setItem(lock(),tx)
  link('receipt',tx)
})
async function init(){
  draw()
  await poll()
  setInterval(remaining,1000)
  setInterval(poll,5000)
}
if (window.top===window.self) init()
