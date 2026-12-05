import axios from 'axios'
import { api } from './client'

export async function withSessionCsrf<T>(send: () => Promise<T>): Promise<T> {
  const hasCookie = typeof document !== 'undefined' && /(?:^|;\s*)XSRF-TOKEN=[^;]+/.test(document.cookie)
  if (!hasCookie) await api.get('/sanctum/csrf-cookie')
  try {
    return await send()
  } catch (error) {
    if (!hasCookie || !axios.isAxiosError(error) || error.response?.status !== 419) throw error
    await api.get('/sanctum/csrf-cookie')
    return await send()
  }
}
