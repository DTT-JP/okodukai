package com.example.ui.components

import android.graphics.Bitmap
import androidx.compose.foundation.Image
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.asImageBitmap
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import com.google.zxing.BarcodeFormat
import com.google.zxing.EncodeHintType
import com.google.zxing.qrcode.QRCodeWriter

@Composable
fun QrCodeImage(
  content: String,
  size: Dp = 200.dp,
  modifier: Modifier = Modifier,
) {
  val bitmap =
    remember(content) {
      runCatching {
          val hints = mapOf(EncodeHintType.MARGIN to 1)
          val matrix = QRCodeWriter().encode(content, BarcodeFormat.QR_CODE, 512, 512, hints)
          val w = matrix.width
          val h = matrix.height
          val pixels = IntArray(w * h)
          for (y in 0 until h) {
            val offset = y * w
            for (x in 0 until w) {
              pixels[offset + x] =
                if (matrix.get(x, y)) android.graphics.Color.BLACK else android.graphics.Color.WHITE
            }
          }
          Bitmap.createBitmap(w, h, Bitmap.Config.ARGB_8888).apply {
            setPixels(pixels, 0, w, 0, 0, w, h)
          }
        }
        .getOrNull()
    }

  if (bitmap != null) {
    Box(
      modifier =
        modifier
          .clip(RoundedCornerShape(14.dp))
          .background(Color.White)
          .padding(10.dp)
    ) {
      Image(
        bitmap = bitmap.asImageBitmap(),
        contentDescription = "2段階認証用QRコード",
        modifier = Modifier.size(size),
      )
    }
  }
}
