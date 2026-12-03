{{- define "planeNative.name" -}}
{{- printf "%s-native" (.Release.Name | trunc 45 | trimSuffix "-") -}}
{{- end -}}

{{- define "planeNative.container" -}}
image: {{ required "set image to the native release image" .Values.image | quote }}
imagePullPolicy: {{ .Values.imagePullPolicy }}
envFrom:
  - secretRef:
      name: {{ required "set existingSecret to the database and application-key Secret" .Values.existingSecret | quote }}
env:
  - {name: PLANE_RUNTIME, value: native}
  - {name: APP_ENV, value: production}
  - {name: DB_CONNECTION, value: pgsql}
  - {name: APP_URL, value: {{ required "set appUrl to the public origin" .Values.appUrl | quote }}}
  - {name: PLANE_ASSET_DISK, value: {{ .Values.assetDisk | quote }}}
securityContext:
  allowPrivilegeEscalation: false
  capabilities: {drop: ["ALL"]}
{{- end -}}
