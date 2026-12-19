package com.example.ui.components

import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.CalendarMonth
import androidx.compose.material3.DatePicker
import androidx.compose.material3.DatePickerDialog
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.rememberDatePickerState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import com.example.ui.util.Formatters
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale
import java.util.TimeZone

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun DatePickerField(
  label: String,
  isoDate: String,
  onIsoDateChange: (String) -> Unit,
  modifier: Modifier = Modifier,
  testTag: String = "date_picker_field",
) {
  var showDialog by remember { mutableStateOf(false) }

  OutlinedTextField(
    value = if (isoDate.isNotBlank()) Formatters.formatSlashDate(isoDate) else "",
    onValueChange = { raw ->
      val normalized = raw.replace('/', '-').trim()
      if (Regex("^\\d{4}-\\d{2}-\\d{2}$").matches(normalized)) {
        onIsoDateChange(normalized)
      }
    },
    readOnly = true,
    label = { Text(label) },
    placeholder = { Text("yyyy/mm/dd") },
    trailingIcon = {
      IconButton(
        onClick = { showDialog = true },
        modifier = Modifier.testTag("${testTag}_btn"),
      ) {
        Icon(Icons.Rounded.CalendarMonth, contentDescription = "日付を選択")
      }
    },
    singleLine = true,
    modifier = modifier.fillMaxWidth().testTag(testTag),
  )

  if (showDialog) {
    val initialMillis = remember(isoDate) { isoToUtcMillis(isoDate) }
    val pickerState = rememberDatePickerState(initialSelectedDateMillis = initialMillis)

    DatePickerDialog(
      onDismissRequest = { showDialog = false },
      confirmButton = {
        TextButton(
          onClick = {
            pickerState.selectedDateMillis?.let { ms ->
              onIsoDateChange(utcMillisToIso(ms))
            }
            showDialog = false
          }
        ) {
          Text("決定")
        }
      },
      dismissButton = {
        TextButton(onClick = { showDialog = false }) { Text("キャンセル") }
      },
    ) {
      DatePicker(state = pickerState)
    }
  }
}

private fun isoToUtcMillis(iso: String): Long? {
  if (iso.isBlank()) return null
  return runCatching {
      val sdf = SimpleDateFormat("yyyy-MM-dd", Locale.US).apply {
        timeZone = TimeZone.getTimeZone("UTC")
      }
      sdf.parse(iso)?.time
    }
    .getOrNull()
}

private fun utcMillisToIso(millis: Long): String {
  val sdf = SimpleDateFormat("yyyy-MM-dd", Locale.US).apply {
    timeZone = TimeZone.getTimeZone("UTC")
  }
  return sdf.format(Date(millis))
}
