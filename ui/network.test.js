import test from 'node:test'
import assert from 'node:assert/strict'
import { ZeroAddress, parseUnits } from 'ethers'
import { send, validate } from './network.js'

const from='0x'+'1'.repeat(40)
const sp={test: true, chainId:31337, token:ZeroAddress, symbol:'TEST', address:'0x'+'2'.repeat(40), amount:'10.60',expiresAt:Date.now()+60000}
const bsc={...sp,test: false,chainId:56,token:'0x55d398326f99059fF775485246999027B3197955',symbol:'USDT'}
const hash='0x'+'a'.repeat(64)
function provider(){
  return {chain:'0x38',added:false,protected:false,async request({method,params}){
    if(method==='eth_chainId') return this.chain
    if(method==='eth_accounts') return [from]
    if(method==='wallet_switchEthereumChain'){
      if(!this.added) throw {code:4902}
      this.chain=params[0].chainId
      return
    }
    if(method==='wallet_addEthereumChain'){
      this.metadata=params[0]
      this.added=true
      return
    }
    assert.equal(method,'eth_sendTransaction')
    assert.ok(this.protected)
    this.tx=params[0]
    return hash
  }}
}
test('switch to a configured test network and send exact native value',async()=>{
  const w=provider()
  w.added=true
  assert.equal(await send(sp,w,from,()=>w.protected=true),hash)
  assert.equal(w.chain,'0x7a69')
  assert.equal(w.metadata,undefined)
  assert.deepEqual(w.tx,{from,to:sp.address,value:'0x'+parseUnits('10.60').toString(16)})
})
test('require an existing wallet configuration for custom networks',async()=>{
  const w=provider()
  await assert.rejects(send(sp,w,from,()=>assert.fail()),{code:4902})
  assert.equal(w.metadata,undefined)
})
test('refuse a chain change during checkout',async()=>{
  const w=provider()
  w.added=true
  await assert.rejects(send(sp,w,from,()=>{w.protected=true;w.chain='0x38'}),/Verification failed/)
  assert.equal(w.tx,undefined)
})
test('BSC uses a fixed token transfer with no native value',async()=>{
  const w=provider()
  w.chain='0x1'
  await send(bsc,w,from,()=>w.protected=true)
  assert.deepEqual(w.metadata,{chainId:'0x38',chainName:'BNB Smart Chain Mainnet',
    nativeCurrency:{name:'BNB Chain Native Token',symbol:'BNB',decimals:18},
    rpcUrls:['https://bsc-dataseed1.bnbchain.org'],blockExplorerUrls:['https://bscscan.com']})
  const data='0xa9059cbb'+bsc.address.slice(2).padStart(64,'0')+parseUnits('10.60').toString(16).padStart(64,'0')
  assert.deepEqual(w.tx,{from,to:bsc.token,value:'0x0',data})
})
test('reject mismatched network and asset configurations',()=>{
  assert.throws(()=>validate({...bsc,test:true}),/Verification failed/)
  assert.throws(()=>validate({...sp,token:bsc.token}),/Verification failed/)
})
