# Cópia e restauro da base de dados e das provas

## Âmbito

Este procedimento destina-se a uma instalação local isolada, com dados
fictícios. A recuperação inclui a base MySQL/MariaDB e os ficheiros
privados do disco `task_evidence`. A base guarda os metadados e o caminho
relativo de cada prova. Os ficheiros são recuperados a partir da cópia
do armazenamento.

## Preparar a cópia

1. Escolher uma tarefa fictícia com uma prova que possa ser descarregada
   por um supervisor. Anotar os IDs da tarefa e da prova.
2. Confirmar a base de origem e o caminho efetivo do disco, a partir da
   pasta `api`:

   ```powershell
   php artisan tinker --execute='dump(DB::connection()->getDatabaseName(), config("filesystems.disks.task_evidence.root"));'
   ```

   O caminho por defeito é `storage/app/private/task-evidences` e pode
   ser alterado através de `TASK_EVIDENCE_PATH`.
3. Pausar a API, o scheduler e o worker da instalação local de origem
   durante a cópia para evitar alterações aos dados e às provas.
4. Exportar a estrutura e os dados da base em formato SQL. Confirmar
   que o ficheiro não força a seleção da base de origem.
5. Copiar a pasta das provas, preservando todos os caminhos relativos.
   Guardar o SQL e os ficheiros num local privado fora do Git.

## Restaurar numa instalação isolada

1. Criar uma base local vazia, por exemplo `cleancheck_restore_s7`.
   Selecionar essa base antes de importar o SQL.
2. Copiar as provas para uma pasta dedicada ao restauro, fora da raiz
   pública. A estrutura original deve ser preservada a partir dessa raiz.
3. Numa instalação separada da API, configurar `DB_DATABASE` para a base
   restaurada e `TASK_EVIDENCE_PATH` para a pasta restaurada. Usar
   credenciais locais e manter o `.env` fora do Git.
4. Executar `php artisan config:clear` e repetir o comando de verificação
   da base e do disco. Confirmar ambos os destinos antes de executar
   `php artisan migrate:status`.
5. Aplicar eventuais migrations pendentes na base restaurada, usando a
   versão da API escolhida para o ensaio. Preservar os dados importados.
6. Iniciar a API restaurada e autenticar-se novamente para validar os
   dados e as permissões.

## Verificar a recuperação e os acessos

- Abrir a tarefa fictícia e confirmar os dados e a referência à prova.
- Descarregar a prova com uma conta de supervisor e comparar o SHA-256
  do ficheiro descarregado com o da cópia original.
- Pedir o mesmo endereço de download sem sessão e confirmar que o ficheiro
  não é devolvido. Repetir com uma conta de prestador e confirmar a recusa
  na rota reservada à gestão.
- Confirmar que o disco privado fica fora da raiz pública. No ambiente
  publicado, verificar também o estado de `APP_DEBUG`, os cookies seguros
  em HTTPS e as origens web autorizadas. Registar o ambiente efetivamente
  verificado.

## Registo do ensaio

| Verificação | Estado | Evidência a registar |
|---|---|---|
| Importação SQL | Pendente | Base de destino, commit da API e estado das migrations |
| Recuperação da tarefa | Pendente | ID fictício e dados recuperados |
| Recuperação da prova | Pendente | ID da prova, download e comparação SHA-256 |
| Acesso sem sessão e com perfil de prestador | Pendente | Respostas observadas e confirmação de que o ficheiro não foi devolvido |
| Configuração e armazenamento privado | Pendente | Ambiente, verificações efetuadas e lacunas |