// Klien API: semua request lewat sini agar cookie session dan token CSRF selalu terkirim.

let csrfToken = null
let onUnauthorized = null
let onActivity = null

/** Dipanggil setelah request aktif berhasil (dipakai penghitung sisa sesi). */
export function setActivityHandler(handler) {
  onActivity = handler
}

export function setCsrfToken(token) {
  csrfToken = token
}

export function setUnauthorizedHandler(handler) {
  onUnauthorized = handler
}

export class ApiError extends Error {
  constructor(status, message, errors = {}) {
    super(message)
    this.status = status
    this.errors = errors
  }
}

function handleFailure(status, data) {
  if (status === 401 && onUnauthorized) onUnauthorized()
  const message = data?.message || (status === 0 ? 'Tidak dapat terhubung ke server.' : `Terjadi kesalahan (${status}).`)
  return new ApiError(status, message, data?.errors || {})
}

export async function api(path, { method = 'GET', body, query, passive = false } = {}) {
  const url = new URL('/api' + path, window.location.origin)
  if (query) {
    Object.entries(query).forEach(([k, v]) => {
      if (v !== undefined && v !== null && v !== '') url.searchParams.set(k, v)
    })
  }

  const headers = { Accept: 'application/json' }
  if (body !== undefined) headers['Content-Type'] = 'application/json'
  if (method !== 'GET' && csrfToken) headers['X-CSRF-Token'] = csrfToken
  // Request otomatis tidak memperpanjang sesi di server.
  if (passive) headers['X-Passive'] = '1'

  let res
  try {
    res = await fetch(url, {
      method,
      headers,
      credentials: 'same-origin',
      body: body !== undefined ? JSON.stringify(body) : undefined,
    })
  } catch {
    throw handleFailure(0, null)
  }

  if (res.ok && !passive && onActivity) onActivity()
  if (res.status === 204) return null
  let data = null
  try {
    data = await res.json()
  } catch {
    /* respons bukan JSON */
  }
  if (!res.ok) throw handleFailure(res.status, data)
  return data
}

// Kirim FormData (mis. upload logo) dengan cookie session dan token CSRF.
export async function apiForm(path, formData) {
  let res
  try {
    res = await fetch('/api' + path, {
      method: 'POST',
      headers: { Accept: 'application/json', ...(csrfToken ? { 'X-CSRF-Token': csrfToken } : {}) },
      credentials: 'same-origin',
      body: formData,
    })
  } catch {
    throw handleFailure(0, null)
  }
  let data = null
  try {
    data = await res.json()
  } catch {
    /* bukan JSON */
  }
  if (!res.ok) throw handleFailure(res.status, data)
  return data
}

// Upload memakai XMLHttpRequest agar progres bisa ditampilkan.
export function uploadDocument(formData, onProgress) {
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest()
    xhr.open('POST', '/api/documents')
    xhr.withCredentials = true
    xhr.setRequestHeader('Accept', 'application/json')
    if (csrfToken) xhr.setRequestHeader('X-CSRF-Token', csrfToken)

    xhr.upload.onprogress = (e) => {
      if (e.lengthComputable && onProgress) onProgress(Math.round((e.loaded / e.total) * 100))
    }
    xhr.onload = () => {
      let data = null
      try {
        data = JSON.parse(xhr.responseText)
      } catch {
        /* abaikan */
      }
      if (xhr.status >= 200 && xhr.status < 300) {
        if (onActivity) onActivity()
        resolve(data)
      }
      else if (xhr.status === 413 && !data) reject(new ApiError(413, 'Ukuran file melebihi batas maksimum server.'))
      else reject(handleFailure(xhr.status, data))
    }
    xhr.onerror = () => reject(handleFailure(0, null))
    xhr.send(formData)
  })
}
