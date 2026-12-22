import { Interface, ZeroAddress, getAddress, parseUnits, toQuantity } from 'ethers'

const bscToken = '0x55d398326f99059fF775485246999027B3197955'
const contracts = new Interface(['function transfer(address,uint256)'])
export const assert = ok => { if (!ok) throw Error('Verification failed') }
export const validHash = hash => typeof hash === 'string' && /^0x[\da-f]{64}$/i.test(hash)
export const isTest = invoice => invoice.test === true
export const explorer = invoice => isTest(invoice) ? null : 'https://bscscan.com'
export function validate(invoice) {
  const { test, chainId, token, symbol, address, amount, expiresAt } = invoice
  assert(Number.isSafeInteger(chainId) && chainId > 0 && typeof test === 'boolean')
  assert(test ? chainId !== 56 && token === ZeroAddress && symbol === (chainId === 78756 ? 'USDSP' : 'TEST')
    : chainId === 56 && getAddress(token) === bscToken && symbol === 'USDT')
  assert(getAddress(address) !== ZeroAddress && getAddress(address) !== getAddress(token))
  assert(/^\d{1,15}\.\d{2}$/.test(amount) && parseUnits(amount) > 0n && Number.isSafeInteger(expiresAt))
  return invoice
}
export async function request(url) {
  const response = await fetch(url, { credentials: 'omit', referrerPolicy: 'no-referrer', cache: 'no-store',
    redirect: 'error', signal: AbortSignal.timeout(18000) })
  assert(response.ok)
  return response.json()
}
export async function send(invoice, wallet, from, protect) {
  validate(invoice)
  const chainId = toQuantity(invoice.chainId)
  const test = isTest(invoice)
  const call = (method, params = []) => wallet.request({ method, params })
  if (await call('eth_chainId') !== chainId) {
    try {
      await call('wallet_switchEthereumChain', [{ chainId }])
    } catch (error) {
      if (error.code !== 4902 || test) throw error
      await call('wallet_addEthereumChain', [{ chainId, chainName: 'BNB Smart Chain Mainnet',
        nativeCurrency: { name: 'BNB Chain Native Token', symbol: 'BNB', decimals: 18 },
        blockExplorerUrls: [explorer(invoice)], rpcUrls: ['https://bsc-dataseed1.bnbchain.org'] }])
      await call('wallet_switchEthereumChain', [{ chainId }])
    }
  }
  const value = parseUnits(invoice.amount)
  const tx = test ? { from, to: invoice.address, value: toQuantity(value) } :
    { from, to: bscToken, value: '0x0', data: contracts.encodeFunctionData('transfer', [invoice.address, value]) }
  assert(await call('eth_chainId') === chainId && getAddress((await call('eth_accounts'))[0]) === from)
  await protect()
  assert(await call('eth_chainId') === chainId && getAddress((await call('eth_accounts'))[0]) === from)
  const hash = await call('eth_sendTransaction', [tx])
  assert(validHash(hash))
  return hash
}
