import apiClient from './client'

export const get = async <T = any>(url: string, params?: Record<string, unknown>): Promise<T> =>
  (await apiClient.get(url, { params })).data
export const post = async <T = any>(url: string, body?: unknown): Promise<T> => (await apiClient.post(url, body)).data
export const put = async <T = any>(url: string, body?: unknown): Promise<T> => (await apiClient.put(url, body)).data
export const del = async <T = any>(url: string): Promise<T> => (await apiClient.delete(url)).data
