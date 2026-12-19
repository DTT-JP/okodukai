package com.example.data.network

import okhttp3.Cookie
import okhttp3.CookieJar
import okhttp3.HttpUrl
import java.util.concurrent.ConcurrentHashMap

/**
 * Thread-safe in-memory CookieJar that preserves PHP session cookies (KAKEIBO_SID, KAKEIBO_VK, etc.)
 * across requests while respecting cookie expiration and path/domain matching.
 */
class InMemoryCookieJar : CookieJar {
  private val store = ConcurrentHashMap<String, MutableList<Cookie>>()

  override fun saveFromResponse(url: HttpUrl, cookies: List<Cookie>) {
    val hostKey = url.host.lowercase()
    val list = store.getOrPut(hostKey) { mutableListOf() }
    synchronized(list) {
      val now = System.currentTimeMillis()
      for (newCookie in cookies) {
        list.removeAll { existing ->
          existing.name == newCookie.name && existing.path == newCookie.path
        }
        if (newCookie.expiresAt > now) {
          list.add(newCookie)
        }
      }
    }
  }

  override fun loadForRequest(url: HttpUrl): List<Cookie> {
    val now = System.currentTimeMillis()
    val result = mutableListOf<Cookie>()
    val urlHost = url.host.lowercase()
    for ((_, list) in store) {
      synchronized(list) {
        list.removeAll { it.expiresAt <= now }
        for (cookie in list) {
          if (cookie.matches(url) || domainMatches(urlHost, cookie.domain.lowercase())) {
            if (url.isHttps || !cookie.secure) {
              result.add(cookie)
            }
          }
        }
      }
    }
    return result
  }

  private fun domainMatches(urlHost: String, cookieDomain: String): Boolean {
    if (urlHost == cookieDomain) return true
    return urlHost.endsWith(".$cookieDomain")
  }

  fun clear() {
    store.clear()
  }
}
